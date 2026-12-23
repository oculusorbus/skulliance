<?php
// ─── NFT image caching — shared library ──────────────────────────────────────
// Extracted from the nightly CLI script so web-context callers (AJAX self-heal)
// and the CLI worker pool share one implementation.
//
// Return shape: ['status' => ..., 'url' => ..., 'message' => ...]
//   status values:
//     'cached'  — newly fetched and written locally
//     'exists'  — already on disk, no work done
//     'skipped' — empty / malformed CID, video/audio/app mime, or locked
//     'error'   — all gateways failed or Imagick failed
//   url — web path like "/staking/images/nfts/{project}/{collection}/{md5}.{ext}"
//         on cached/exists; null otherwise
//   message — human-readable detail (also echoed when $verbose is true)

// Route ImageMagick's disk-spillover temp files out of CageFS's hidden /tmp
// and into a path under the user's home directory. Spillover triggers when
// an image exceeds the 256MB Imagick memory limit set per-instance below
// (large animated GIFs, hi-res PNGs); spill files can run hundreds of MB
// each. In CageFS /tmp they're invisible to du/find, so leaks from worker
// processes killed mid-fetch piled up unseen. With MAGICK_TMPDIR pointed
// here, a cleanup cron can keep the directory bounded.
$magick_tmp_dir = '/home/jeremiah/magick-tmp';
@mkdir($magick_tmp_dir, 0700, true);
putenv("MAGICK_TMPDIR=$magick_tmp_dir");

/**
 * Does nfts.ipfs hold a whole URL rather than a bare CID?
 *
 * The column has held a bare CID for every Cardano and XRPL row ever
 * written. A collection that hosts its own art stores the absolute URL
 * instead (Solana's OMEN serves from omenati.com), and every rule in this
 * file that assumes a CID -- the length floor, the "ipfs/" strip, the
 * gateway race -- has to step aside for it. One predicate so the two
 * functions below cannot disagree about which kind of value they have.
 */
function _ipfs_is_url(string $ipfs): bool {
    return (bool)preg_match('~^https?://~i', $ipfs);
}

/*
 * THE GATEWAY LIST, REQUIRED BY THE FILE THAT USES IT.
 *
 * cacheNFTImage() has always called ipfs_gateways() and this file has never
 * loaded it. It survived in exactly one place -- db.php requires it INSIDE
 * ensureNFTImageCached(), so anything that happened to call that first had
 * the function defined by luck. Nothing else did:
 *
 *   image-cache.php, the nightly pass, includes db.php and this file and
 *   calls neither, so every NFT with an IPFS CID died on an undefined
 *   function. That is why the nightly "wasn't catching everything" -- it was
 *   catching almost nothing, and only the self-hosted-URL rows worked.
 *
 *   ajax/cache-nft-image.php caught the same fatal and reported it as a
 *   per-image failure, which is how it finally became visible.
 *
 * Required here rather than in each caller because this is the file that
 * calls it; a dependency satisfied by whoever happens to include you first
 * is not satisfied.
 */
require_once __DIR__ . '/ipfs-gateways.php';

function cacheNFTImage(
    string $ipfs,
    int $collection_id,
    int $project_id,
    ?string $base_path = null,
    bool $verbose = false,
    int $wid = 0,
    ?string $label = null,
    int $max_fetch_seconds = 0
): array {
    if ($base_path === null) {
        $base_path = dirname(__DIR__) . '/images/nfts/';
    }
    $prefix = $label ? "$label " : '';

    $emit = function(string $msg) use ($verbose, $prefix) {
        if ($verbose) echo "  {$prefix}{$msg}\n";
        return $msg;
    };

    $is_url      = _ipfs_is_url($ipfs);
    $clean_check = $is_url ? $ipfs : str_replace('ipfs/', '', $ipfs);
    if (empty(trim($clean_check))) {
        return ['status' => 'skipped', 'url' => null,
                'message' => $emit("[SKIP]   Empty IPFS hash for collection $collection_id")];
    }
    $dir = $base_path . $project_id . '/' . $collection_id . '/';
    $md5 = md5($ipfs);
    $web_base = '/staking/images/nfts/' . $project_id . '/' . $collection_id . '/' . $md5;

    // ── Skip obviously malformed CIDs before any network activity ─────────────
    /*
     * NOT APPLIED TO A URL, and this one would have bitten silently: the
     * floor exists because a CID shorter than 46 characters is truncated,
     * but "https://omenati.com/art/01998.jpg" is 33 and perfectly valid.
     * Every Solana OMEN image would have been skipped here, before any
     * network activity, and the only trace would be a [SKIP] line calling a
     * working URL a malformed CID.
     */
    if (!$is_url && !str_contains($ipfs, 'data:image/svg+xml;base64')) {
        $cid_check = trim($clean_check);
        if (strlen($cid_check) < 46 || stripos($cid_check, 'ImageCID') !== false) {
            return ['status' => 'skipped', 'url' => null,
                    'message' => $emit("[SKIP]   Malformed CID '$cid_check' (collection $collection_id)")];
        }
    }

    if (!is_dir($dir)) @mkdir($dir, 0755, true);

    // ── On-chain SVG: save directly from base64 data, no HTTP fetch needed ──
    if (str_contains($ipfs, 'data:image/svg+xml;base64')) {
        $filepath = $dir . $md5 . '.svg';
        if (file_exists($filepath)) {
            return ['status' => 'exists', 'url' => $web_base . '.svg',
                    'message' => "[EXISTS] $filepath"];
        }
        $comma = strpos($ipfs, ',');
        if ($comma === false) {
            return ['status' => 'error', 'url' => null,
                    'message' => $emit("[ERROR] Malformed SVG data URI for md5 $md5")];
        }
        $svg = base64_decode(substr($ipfs, $comma + 1));
        if (file_put_contents($filepath, $svg) !== false) {
            return ['status' => 'cached', 'url' => $web_base . '.svg',
                    'message' => $emit("[SVG]    $filepath")];
        }
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] Could not write SVG $filepath")];
    }

    // ── Check if already cached (any extension) ──────────────────────────────
    $existing = glob($dir . $md5 . '.*');
    // Filter out the lock file if it's colocated (belt-and-suspenders — lock
    // files live in sys_get_temp_dir() but defend against misconfig anyway).
    $existing = array_filter($existing, fn($p) => !str_ends_with($p, '.lock'));
    if (!empty($existing)) {
        $ext = pathinfo(reset($existing), PATHINFO_EXTENSION);
        return ['status' => 'exists', 'url' => $web_base . '.' . $ext,
                'message' => ''];
    }

    // ── Concurrent-request lock: skip if another process is already fetching
    //     this same CID within the last 5 minutes (stale locks get overridden).
    $lock_path = sys_get_temp_dir() . '/nft-img-' . $md5 . '.lock';
    $lock_stale_after = 300;
    if (file_exists($lock_path) && (time() - filemtime($lock_path)) < $lock_stale_after) {
        return ['status' => 'skipped', 'url' => null,
                'message' => $emit("[SKIP]   Another process is caching $md5")];
    }
    @file_put_contents($lock_path, (string) time());

    try {
        $result = _doCacheFetch($ipfs, $collection_id, $project_id, $dir, $md5, $web_base, $wid, $emit, $max_fetch_seconds);
        /*
         * AND A THUMB WHILE WE ARE HERE.
         *
         * The picture this just wrote is full-size art -- 1000px and up --
         * and several screens show it in a 64px box, which at 3.8MB of
         * decoded bitmap each is what was taking iPhones off the Barracks
         * page. nft_thumb() makes a 128px copy beside it, and the only
         * moment that costs nothing extra is right here, where the bytes
         * are already on disk and nobody is waiting on a page.
         *
         * Guarded and ignored on failure: this function's job is the
         * original, and a missing thumb only means the renderer makes one
         * later or serves the full size, which is what it did before.
         */
        if (is_array($result) && ($result['status'] ?? '') === 'cached' && !empty($result['url'])) {
            $thumb_lib = __DIR__ . '/nft-thumb.php';
            if (is_file($thumb_lib)) {
                require_once $thumb_lib;
                if (function_exists('nft_thumb_source')) {
                    $src = nft_thumb_source($result['url']);
                    if ($src !== '') @nft_thumb_make($src, nft_thumb_path($src));
                }
            }
        }
        return $result;
    } finally {
        @unlink($lock_path);
    }
}

function _doCacheFetch(
    string $ipfs,
    int $collection_id,
    int $project_id,
    string $dir,
    string $md5,
    string $web_base,
    int $wid,
    callable $emit,
    int $max_fetch_seconds = 0
): array {
    // ── Fetch with gateway fallback and retry ────────────────────────────────
    /*
     * nfts.ipfs HOLDS ONE OF TWO THINGS.
     *
     * A bare CID, for every Cardano and XRPL row ever written, which is why
     * _fetchRace() builds its URL as gateway . value. Or a whole absolute
     * http(s) URL, for a collection that hosts its own art -- Solana's OMEN
     * serves from omenati.com and has no CID to race for.
     *
     * An absolute URL therefore gets exactly one "gateway", the empty
     * string, so gateway . value is the URL itself and the racing machinery
     * below works unchanged with a field of one. Nothing else in this
     * function needs to know the difference.
     *
     * The str_replace is skipped for a URL as well, and that is not
     * cosmetic: a path containing "ipfs/" (an artist hosting at
     * https://host/ipfs/thing.png) would otherwise be edited into a
     * different URL that 404s.
     */
    $is_url     = _ipfs_is_url($ipfs);
    $clean_ipfs = $is_url ? $ipfs : str_replace('ipfs/', '', $ipfs);

    /* ONE list, in lib/ipfs-gateways.php, with the measurements behind
     * its order. Racing means a dead entry costs no wall clock -- which is
     * exactly why four dead ones sat here unnoticed. */
    $gateways = $is_url ? [''] : ipfs_gateways();
    // Rotate the starting gateway per worker so concurrent CLI workers don't
    // all hammer the same gateway first. Meaningless for a single origin.
    if (!$is_url) {
        $offset   = $wid % count($gateways);
        $gateways = array_merge(
            array_slice($gateways, $offset),
            array_slice($gateways, 0, $offset)
        );
    }

    $_fetch_started = microtime(true);
    $body         = false;
    $content_type = '';
    $http_code    = 0;
    $tried_url    = '';
    $web_mode     = $max_fetch_seconds > 0;
    $budget       = $web_mode ? $max_fetch_seconds : 45;

    // Race all gateways concurrently — first valid response wins, losers
    // get aborted. With public gateways there's no clear primary, so racing
    // is both the fastest path and the most resilient to any one gateway
    // being slow or missing the CID.
    $race = _fetchRace($gateways, $clean_ipfs, $budget, $emit, $web_mode ? 5 : 10);
    if ($race['ok']) {
        $body         = $race['body'];
        $content_type = $race['mime'];
        $http_code    = 200;
        $tried_url    = $race['url'];
    }

    /* The race answered, with something no <img> can render. Same outcome as
       the [SKIP] below, which only ever saw mimes the race now filters out
       before this function gets a body at all. */
    if (!$race['ok'] && !empty($race['skipped'])) {
        return ['status' => 'skipped', 'url' => null,
                'message' => $race['message']];
    }
    if ($body === false || $http_code === 0) {
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] All gateways failed for $clean_ipfs")];
    }
    if ($http_code >= 400) {
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] HTTP $http_code fetching $tried_url (mime: $content_type)")];
    }

    $mime = trim(explode(';', $content_type)[0]);

    // Skip video/audio/application content
    foreach (['video/', 'audio/', 'application/'] as $type) {
        if (str_starts_with($mime, $type)) {
            return ['status' => 'skipped', 'url' => null,
                    'message' => $emit("[SKIP]   $tried_url ($mime)")];
        }
    }

    $ext_map = [
        'image/jpeg'    => 'jpg',
        'image/png'     => 'png',
        'image/gif'     => 'gif',
        'image/svg+xml' => 'svg',
        'image/webp'    => 'webp',
    ];
    $ext = $ext_map[$mime] ?? 'jpg';

    if ($ext === 'svg') {
        $filepath = $dir . $md5 . '.svg';
        if (file_put_contents($filepath, $body) !== false) {
            return ['status' => 'cached', 'url' => $web_base . '.svg',
                    'message' => $emit("[SVG]    $filepath")];
        }
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] Could not write SVG $filepath")];
    }

    $filepath = $dir . $md5 . '.' . $ext;

    /*
     * A BUDGET THE SERVER CAN ACTUALLY KEEP.
     *
     * set_time_limit() does not count time spent outside PHP on Linux, so it
     * never bounded either half of this: not the curl race, and not Imagick,
     * which is C and can spend a long time on a LANCZOS resize or coalescing
     * an animated GIF frame by frame. A request that looked capped at 15
     * seconds could run far past it, and a caller that gave up at 25 left it
     * running while starting another -- which is how a strictly serial loop
     * managed to saturate PHP-FPM.
     *
     * So when a budget was given and the fetch has already spent it, the
     * bytes are written as they came rather than starting work with no
     * ceiling. An unresized copy is a worse cache entry and a much better
     * outcome than an unbounded one: it is on disk, it loads locally, and
     * the nightly pass -- which has no caller waiting and a 45s budget --
     * will replace it properly.
     */
    if ($web_mode && (microtime(true) - $_fetch_started) > $budget) {
        if (file_put_contents($filepath, $body) !== false) {
            return ['status' => 'cached', 'url' => $web_base . '.' . $ext,
                    'message' => $emit("[CACHED] $filepath (unresized: fetch used the budget)")];
        }
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] Out of time and could not write $filepath")];
    }

    /*
     * TOO BIG TO PROCESS IS NOT TOO BIG TO KEEP.
     *
     * Imagick was the thing actually hanging. Five of these ran for eleven
     * to fourteen MINUTES and took the site down with them, and none of it
     * was the network: the gateway race is bounded by CURLOPT_TIMEOUT and a
     * total budget, and honours both. It was the resize.
     *
     * Past the 256MB limit set below, ImageMagick spills to disk and a
     * LANCZOS pass over a hi-res PNG -- or coalescing an animated GIF frame
     * by frame -- grinds through hundreds of megabytes of temp files. The
     * header of this file has warned about those spill files all along; what
     * was missing was anything that declined to create them.
     *
     * So an oversized payload is written exactly as it arrived. It is a
     * worse cache entry than a resized one and an enormously better outcome
     * than a worker held for a quarter of an hour: it is on disk, it loads
     * locally, and it is the original art rather than nothing.
     */
    $bytes = strlen($body);
    if ($web_mode && $bytes > 8 * 1024 * 1024) {
        if (file_put_contents($filepath, $body) !== false) {
            return ['status' => 'cached', 'url' => $web_base . '.' . $ext,
                    'message' => $emit("[CACHED] $filepath (unresized: "
                                     . round($bytes / 1048576, 1) . "MB)")];
        }
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] Could not write oversized $filepath")];
    }

    try {
        $imagick = new Imagick();
        $imagick->setResourceLimit(Imagick::RESOURCETYPE_MEMORY, 256 * 1024 * 1024);
        $imagick->setResourceLimit(Imagick::RESOURCETYPE_MAP, 256 * 1024 * 1024);
        /*
         * AND A CLOCK IMAGEMAGICK ITSELF HONOURS. set_time_limit() does not
         * count time spent in C, so it never touched this; RESOURCETYPE_TIME
         * is ImageMagick's own limit and it aborts the operation rather than
         * running to completion. Guarded, because the constant is not in
         * every build -- where it is missing the size check above is the
         * only brake, which is why that one is not conditional on it.
         */
        if (defined('Imagick::RESOURCETYPE_TIME')) {
            $left = $web_mode ? max(5, (int)($budget - (microtime(true) - $_fetch_started))) : 60;
            @$imagick->setResourceLimit(constant('Imagick::RESOURCETYPE_TIME'), $left);
        }
        $imagick->readImageBlob($body);

        $width = $imagick->getImageWidth();
        if ($width > 1000) {
            if ($ext === 'gif') {
                $imagick = $imagick->coalesceImages();
                foreach ($imagick as $frame) {
                    $frame->resizeImage(1000, 0, Imagick::FILTER_LANCZOS, 1);
                }
                $imagick = $imagick->deconstructImages();
            } else {
                $imagick->resizeImage(1000, 0, Imagick::FILTER_LANCZOS, 1);
            }
        }

        $imagick->writeImages($filepath, true);
        $imagick->clear();
        $imagick->destroy();

        return ['status' => 'cached', 'url' => $web_base . '.' . $ext,
                'message' => $emit("[CACHED] $filepath")];
    } catch (Exception $e) {
        /*
         * THE ART IS ALREADY DOWNLOADED. THROWING IT AWAY IS THE WORST
         * OF THE THREE OUTCOMES.
         *
         * Reported from the Save Artwork screen: "0 of 1 saved", with
         * `Imagick failed ... time limit exceeded @ GetImagePixelCache`.
         * That is ImageMagick's own RESOURCETYPE_TIME, set a few lines
         * up to whatever is left of the web budget after the gateway
         * race -- so a slow gateway leaves the resize five seconds and
         * the resize loses. The bytes were fine. They were in $body the
         * whole time, and this returned an error and dropped them.
         *
         * The decision is already made further up this same function,
         * for a payload over 8MB: an unresized copy "is on disk, it
         * loads locally, and it is the original art rather than
         * nothing". A resize that failed is the same situation arrived
         * at differently, so it gets the same answer.
         *
         * It matters more than it used to. Art that is not cached is
         * served from an IPFS gateway at full size, and full-size art in
         * a 64px box is what takes iPhones off the Barracks page --
         * nft_thumb() can only shrink a picture that is on our disk.
         */
        $raw = @file_put_contents($filepath, $body);
        if ($raw !== false) {
            return ['status' => 'cached', 'url' => $web_base . '.' . $ext,
                    'message' => $emit("[CACHED] $filepath (unresized: resize failed -- "
                                     . $e->getMessage() . ")")];
        }
        return ['status' => 'error', 'url' => null,
                'message' => $emit("[ERROR] Imagick failed for $tried_url: " . $e->getMessage())];
    }
}

// ── Concurrent gateway race ──────────────────────────────────────────────────
// Fires all gateway requests in parallel via curl_multi_*. First handle that
// returns 2xx with an image-ish content-type wins; remaining handles get
// aborted to free their connections. Total wall time is bounded by
// $budget_seconds — beyond that, whatever's still in flight is dropped.
//
// Returns ['ok' => true, 'body' => ..., 'mime' => ..., 'url' => ...]
//      or ['ok' => false, 'message' => ...]
function _fetchRace(array $gateways, string $clean_ipfs, int $budget_seconds, callable $emit, int $connect_timeout = 5): array {
    $mh      = curl_multi_init();
    $handles = []; // keyed by spl_object_id of the curl handle
    $headers = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        'Accept: image/avif,image/webp,image/apng,image/*,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
    ];
    foreach ($gateways as $gateway) {
        $url = $gateway . $clean_ipfs;
        $ch  = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connect_timeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $budget_seconds);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_multi_add_handle($mh, $ch);
        $handles[spl_object_id($ch)] = ['ch' => $ch, 'url' => $url];
    }

    $start  = microtime(true);
    $winner  = null;
    /* The first non-image mime any gateway answered with, so a video is
       reported as a video rather than as a network failure. */
    $skipped = '';
    $running = null;

    do {
        $exec_status = curl_multi_exec($mh, $running);
        if ($exec_status > CURLM_OK) break;

        // Drain completed handles; first valid 2xx with image-ish mime wins
        while (($info = curl_multi_info_read($mh)) !== false) {
            $ch     = $info['handle'];
            $key    = spl_object_id($ch);
            $h_info = $handles[$key] ?? null;
            if (!$h_info) continue;

            $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $ct   = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);

            if ($info['result'] === CURLE_OK && $code > 0 && $code < 400) {
                $body = curl_multi_getcontent($ch);
                $mime = trim(explode(';', (string) $ct)[0]);
                $is_skip_mime = str_starts_with($mime, 'video/')
                             || str_starts_with($mime, 'audio/')
                             || str_starts_with($mime, 'application/');
                if (!$is_skip_mime && $body !== '' && $body !== false) {
                    $winner = ['body' => $body, 'mime' => $mime, 'url' => $h_info['url']];
                    break 2;
                }
                /*
                 * A GATEWAY THAT ANSWERED IS NOT A GATEWAY THAT FAILED.
                 *
                 * A video answers perfectly well; it is simply not something
                 * an <img> can show, and _doCacheFetch() further down has a
                 * [SKIP] branch that says exactly that. But this race
                 * discarded the response and kept going, every gateway did
                 * the same, and the caller reported "All gateways failed" --
                 * so a holder watching the save bar was told the network was
                 * broken when the truth was that their artwork is an MP4.
                 * Reported from the PERPs pre-reveal placeholder, which is a
                 * 13MB video: filebase and pinata both served it with a 200.
                 *
                 * Remembered rather than returned immediately, because an
                 * EARLIER gateway answering with a video must not stop a
                 * later one from winning with a real image -- some gateways
                 * transcode, and the skip is about this response, not about
                 * the CID.
                 */
                if ($is_skip_mime && $skipped === '') $skipped = $mime;
            }

            // This handle is done with non-success — clean it up but keep racing
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            unset($handles[$key]);
        }

        // Total budget guard
        if ((microtime(true) - $start) >= $budget_seconds) break;

        // Wait briefly for activity (avoid busy-loop)
        if ($running > 0) {
            curl_multi_select($mh, 0.5);
        }
    } while ($running > 0);

    // Cleanup any handles still in the multi (winner's handle plus any losers
    // that never finished). Aborts in-flight transfers.
    foreach ($handles as $h) {
        @curl_multi_remove_handle($mh, $h['ch']);
        @curl_close($h['ch']);
    }
    curl_multi_close($mh);

    if ($winner) {
        return ['ok' => true] + $winner;
    }
    /* Nothing an <img> can use, but something answered: the caller turns this
       into the [SKIP] it already has for the non-raced path. */
    if ($skipped !== '') {
        return ['ok' => false, 'skipped' => $skipped,
                'message' => $emit("[SKIP]   $clean_ipfs ($skipped)")];
    }
    return ['ok' => false,
            'message' => $emit("[ERROR] All gateways failed (raced) for $clean_ipfs")];
}
