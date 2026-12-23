<?php
include '../db.php';
include '../skulliance.php';
require_once __DIR__ . '/../lib/monstrocity-boss-lib.php';

function getBosses($conn) {
    // Set JSON header
    header('Content-Type: application/json');

    // Get user_id from session
    $userId = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;
    if ($userId <= 0) {
        http_response_code(401);
        echo json_encode(['error' => 'User not authenticated']);
        return;
    }

    // Initialize query variables for error logging
    $sql = '';
    $healthSql = '';
    $countSql = '';
    $nftsSql = '';

    try {
        // Query 1: Fetch boss data
        $sql = "
            SELECT 
                p.name AS project_name,
                /* The id, not just the name: the holdings order groups on it,
                   and two projects sharing a display name would otherwise be
                   shuffled into each other. */
                b.project_id AS project_id,
                c.policy AS policy,
                b.id,
                b.name AS boss_name,
                b.health,
                b.max_health,
                b.strength,
                b.speed,
                b.tactics,
                b.size,
                b.powerup,
                p.currency,
				b.theme,
				b.orientation,
                b.extension
            FROM bosses b
            INNER JOIN projects p ON b.project_id = p.id
            INNER JOIN collections c ON b.collection_id = c.id 
			/* ONE ORDER, shared with the admin -- must match
			   monstrocity_boss_order(). GROUPING FIRST: this list is shown
			   unfiltered by default, so without project and collection
			   leading the sort every project's bosses interleave by
			   difficulty and the picker is a jumble. The stats order the
			   ladder inside each group; id last so a full tie is still
			   deterministic. */
			ORDER BY b.project_id ASC, b.collection_id ASC, b.strength ASC, b.speed ASC, b.tactics ASC, b.id ASC
        ";
        $result = $conn->query($sql);
        if (!$result) {
            throw new Exception('Query failed: ' . $conn->error);
        }
        $results = $result->fetch_all(MYSQLI_ASSOC);

        // Check if no bosses exist
        if (empty($results)) {
            echo json_encode([]);
            return;
        }

		// Query 2: Fetch player health for the user
		$healthSql = "
		    SELECT boss_id, health
		    FROM health
		    WHERE user_id = ?
		";
		$healthStmt = $conn->prepare($healthSql);
		if (!$healthStmt) {
		    throw new Exception('Prepare failed: ' . $conn->error);
		}
		$healthStmt->bind_param('i', $userId);
		$healthStmt->execute();
		$healthStmt->bind_result($bossId, $health);
		$healthMap = [];
		while ($healthStmt->fetch()) {
		    // Only cast to int if health is not null
		    $healthMap[$bossId] = $health !== null ? (int)$health : null;
		}
		$healthStmt->close();

        // Query 3: Fetch player counts for participation multiplier
        $countSql = "
            SELECT 
                boss_id,
                COUNT(DISTINCT user_id) AS player_count
            FROM encounters
            WHERE reward = 0
            GROUP BY boss_id
        ";
        $countResult = $conn->query($countSql);
        if (!$countResult) {
            throw new Exception('Query failed: ' . $conn->error);
        }
        $playerCounts = $countResult->fetch_all(MYSQLI_ASSOC);

        // Build player count map
        $playerCountMap = [];
        $maxPlayerCount = 1;
        foreach ($playerCounts as $count) {
            $playerCountMap[$count['boss_id']] = (int)$count['player_count'];
            $maxPlayerCount = max($maxPlayerCount, $count['player_count']);
        }

        /*
         * Query 4: the user's policies, AND HOW MANY OF EACH.
         *
         * It was a DISTINCT, which is all canFight needs. The ordering below
         * needs the count -- "the project bosses they own the most of should
         * show at the top" -- and one grouped query answers both, so the
         * policy list is just the keys of it.
         */
        $nftsSql = 'monstrocity_policy_counts()';
        $policyCounts = monstrocity_policy_counts($conn, $userId);
        $userPolicies = array_keys($policyCounts);

        /* Which collections each boss accepts beyond its own. Absent for a
           boss with nothing attached, which then behaves exactly as before. */
        $bossPolicies = monstrocity_boss_policies($conn);

        // Process results
        $bosses = [];
        foreach ($results as $row) {
            // Calculate participation multiplier (1.0–2.0x)
            $playerCount = isset($playerCountMap[$row['id']]) ? $playerCountMap[$row['id']] : 0;
            $multiplier = max(1.0, 2.0 - ($playerCount / $maxPlayerCount));

            // Slugify boss name (e.g., "Jack O'Treat" -> "jack-o-treat")
            $slugifiedName = strtolower($row['boss_name']);
            $slugifiedName = preg_replace(
                ["/\s+/", "/\'/", "/[^a-z0-9\-]+/", "/-+/"], 
                ["-", "", "-", "-"], 
                $slugifiedName
            );
            $slugifiedName = trim($slugifiedName, '-');

            /*
             * ANY OF THE BOSS'S COLLECTIONS, NOT JUST ITS OWN. bosses has a
             * single collection_id, so a holder whose NFTs sat in the same
             * project's collection on another chain could not fight their own
             * project's boss. The boss's own policy is always in this list,
             * so a boss with nothing attached is unchanged.
             */
            $policies = monstrocity_boss_policy_list(
                $row['policy'],
                isset($bossPolicies[(int)$row['id']]) ? $bossPolicies[(int)$row['id']] : array());
            $canFight = (bool)array_intersect($policies, $userPolicies);

            // Get player health (null if no record, to be set by NFT selection)
            $playerHealth = isset($healthMap[$row['id']]) ? $healthMap[$row['id']] : null;

            $bosses[] = [
                'id' => (int)$row['id'],
                'projectName' => $row['project_name'],
                'projectId' => (int)$row['project_id'],
                /* `policy` kept for anything still reading one; `policies`
                   is what the roster fetch posts. */
                'policy' => $row['policy'],
                'policies' => $policies,
                'name' => $row['boss_name'],
                'health' => (int)$row['health'],
                'maxHealth' => (int)$row['max_health'],
                'strength' => (int)$row['strength'],
                'speed' => $row['speed'] ? (int)$row['speed'] : null,
                'tactics' => (int)$row['tactics'],
                'size' => ucfirst($row['size']),
                'powerup' => capitalizeWords($row['powerup'], ' ') ?: null,
                'bounty' => (int)$row['max_health'],
                'currency' => $row['currency'],
				'theme' => $row['theme'],
				'orientation' => ucfirst($row['orientation']),
                'extension' => $row['extension'],
                'imageUrl' => "images/monstrocity/bosses/{$slugifiedName}.{$row['extension']}",
				'battleDamagedUrl' => "images/monstrocity/bosses/battle-damaged/{$slugifiedName}.{$row['extension']}",
                'playerHealth' => $playerHealth,
                'playerCount' => $playerCount,
                'participationMultiplier' => round($multiplier, 2),
                'canFight' => $canFight
            ];
        }

        /*
         * WHAT YOU HOLD COMES FIRST -- the same idea the theme picker
         * settled on, applied to the boss list.
         *
         * REQUESTED: "they shouldn't have to sift through the entire page or
         * use the dropdown just to get to the bosses they can actually
         * battle."
         *
         * Done HERE rather than in the ORDER BY because the sort is per
         * PROJECT and the counts are per policy -- and because the SQL order
         * is shared with the admin through monstrocity_boss_order(), which
         * has no player and must not move. The projects reorder; each
         * project's bosses keep the order that query gave them.
         */
        $bosses = monstrocity_boss_order_by_holdings($bosses, $policyCounts);

        // Output JSON
        echo json_encode($bosses);

    } catch (Exception $e) {
        // Log error for debugging
        error_log("SQL Error in getBosses: " . $e->getMessage() . "\nMain Query: " . $sql . "\nHealth Query: " . $healthSql . "\nCount Query: " . $countSql . "\nNFTs Query: " . $nftsSql);
        http_response_code(500);
        echo json_encode(['error' => 'Server error: ' . $e->getMessage()]);
    }
}

function capitalizeWords($string, $delimiter = ' ') {
    // Check if the input is a string and not empty
    if (!is_string($string) || $string === '') {
        return $string;
    }

    // Trim leading/trailing spaces to clean input
    $string = trim($string);

    // Use ucwords to capitalize the first letter of each word
    // Pass the delimiter to handle custom word separators (e.g., hyphens)
    $capitalized = ucwords($string, $delimiter);

    return $capitalized;
}

getBosses($conn);

// Close DB Connection
$conn->close();
?>