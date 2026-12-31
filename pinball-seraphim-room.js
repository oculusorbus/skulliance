/*
 * pinball-seraphim-room.js -- the Seraphim room's geometry, in the repo.
 *
 * WHY THIS FILE EXISTS. Every number in admin-seraphim.php -- the ring
 * radii, the blade counts, the head's size and height, the five drawn
 * rails and the serve point -- lived in ONE BROWSER'S localStorage and
 * nowhere else. An afternoon of tracing rails off the art was one
 * "Clear site data" away from gone, and nobody else could see the room
 * he had built. Settings in localStorage was right while the page was
 * a sketchpad; it stopped being right the moment the sketch was the
 * design.
 *
 * SO THE REPO IS THE BASELINE AND THE BROWSER IS THE OVERRIDE. The page
 * still saves every change to localStorage and still restores from it
 * first, so nothing about the way it is used changes. What changes is
 * what happens when there is nothing there: a fresh browser, a cleared
 * one, or anyone else opening the page now gets THIS room rather than
 * an empty board -- and "start over" means back to the committed design
 * rather than back to nothing.
 *
 * CAPTURED 2026-12-30 from the live page, byte-identical: the JSON was
 * read out of localStorage, reassembled here and checked by hash
 * against the original before it was written down.
 *
 * TO UPDATE IT: tune the room in the browser as usual, then say so --
 * the current state is read back out and written here. There is
 * deliberately no button that writes this file, because a design that
 * can be overwritten by a stray slider is not a baseline.
 */
(function (root) {
	'use strict';

	/*
	 * THE HEAD'S OUTLINE, traced from the alpha of the h1 plate.
	 *
	 * "Hit area isn't very accurate for the head shape" -- it was a
	 * circle, and the head is not round: it has a jaw, a crown and a
	 * pair of horns, and a radius that covers the jaw also covers a
	 * lot of empty sky beside the temples.
	 *
	 * Normalised 0..1 on the source plate, so it scales with the art
	 * rather than with a number somebody has to keep in step. `w` and
	 * `h` are that plate's pixel size and are what the aspect comes
	 * from -- the points alone cannot say how tall the shape is.
	 *
	 * 45 points, walked clockwise from the top. Douglas-Peucker off
	 * the alpha edge: enough to keep the jaw and the horn roots,
	 * few enough that a point-in-polygon test per frame is free.
	 */
	var HEAD = {
			"src": "h1",
			"w": 864,
			"h": 1152,
			"pts": [
				[
					0.4838,
					0.0208
				],
				[
					0.4722,
					0.0313
				],
				[
					0.3854,
					0.0365
				],
				[
					0.2975,
					0.0677
				],
				[
					0.2199,
					0.1198
				],
				[
					0.1771,
					0.1719
				],
				[
					0.1771,
					0.2083
				],
				[
					0.1574,
					0.2448
				],
				[
					0.1736,
					0.3021
				],
				[
					0.1481,
					0.3385
				],
				[
					0.1493,
					0.375
				],
				[
					0.1192,
					0.4427
				],
				[
					0.125,
					0.4844
				],
				[
					0.1493,
					0.5208
				],
				[
					0.1227,
					0.5729
				],
				[
					0.1343,
					0.6354
				],
				[
					0.0961,
					0.6927
				],
				[
					0.0914,
					0.7448
				],
				[
					0.1227,
					0.8073
				],
				[
					0.2257,
					0.8958
				],
				[
					0.3576,
					0.9479
				],
				[
					0.39,
					0.9792
				],
				[
					0.4838,
					0.9896
				],
				[
					0.6088,
					0.9792
				],
				[
					0.6412,
					0.9479
				],
				[
					0.7731,
					0.8958
				],
				[
					0.875,
					0.8073
				],
				[
					0.9074,
					0.7448
				],
				[
					0.9028,
					0.6927
				],
				[
					0.8646,
					0.6354
				],
				[
					0.8773,
					0.5833
				],
				[
					0.8495,
					0.5208
				],
				[
					0.8715,
					0.4896
				],
				[
					0.8796,
					0.4479
				],
				[
					0.8484,
					0.375
				],
				[
					0.8519,
					0.3438
				],
				[
					0.8241,
					0.3021
				],
				[
					0.8403,
					0.2448
				],
				[
					0.8206,
					0.2083
				],
				[
					0.8206,
					0.1719
				],
				[
					0.7778,
					0.1198
				],
				[
					0.7014,
					0.0677
				],
				[
					0.6134,
					0.0365
				],
				[
					0.5266,
					0.0313
				],
				[
					0.515,
					0.0208
				]
			]
		};

	/*
	 * THE ROOM ITSELF. `n` are the numeric controls by element id, `s`
	 * the selects, `c` the checkboxes, `rails` the drawn walls as
	 * point lists in table units, and `spawn` where a served ball
	 * starts.
	 *
	 * THE RAILS ARE FIVE CONTINUOUS RUNS, not the hand-drawn pile they
	 * replaced -- "they should be continuous rails, not my hackjob of
	 * multiples because I ran out of mouse space to draw longer." The
	 * originals are still in that browser under
	 * sx-settings-v1-backup-handdrawn; these are the cleaned ones,
	 * Chaikin-smoothed and then thinned.
	 *
	 * THE FOUR GAPS BETWEEN THEM ARE DELIBERATE and are the room's
	 * openings. Anything that rebuilds these must not close them.
	 *
	 * AND THE BATS ARE SET AGAINST THESE RAILS, not chosen freely. bty
	 * was 2.80, which put the left bat's shoulder 0.111 from the open
	 * end of rail one -- and that shoulder has a radius of 0.112, so the
	 * bat was INSIDE the rail. The ball had to climb over a flipper
	 * jammed into the thing feeding it: "the ball has to hump over the
	 * back end of the bat."
	 *
	 * 2.70 clears both ends by about 0.07 -- far under a ball, so
	 * nothing can enter the gap -- and turns the transition downhill,
	 * a 0.05 step from rail to bat instead of a 0.05 climb. Move the
	 * rails and this has to be measured again.
	 */
	var ROOM = {
		v: 1,
		n: {
			"ro": "0.97",
			"ri": "0.63",
			"br": "0.15",
			"no": "19",
			"ni": "12",
			"hp": "5",
			"hp2": "4",
			"hhs": "1.00",
			"gap": "0.2",
			"spin": "3.05",
			"ohp": "4",
			"ihp": "4",
			"secs": "180",
			"hs": "1.6",
			"hy": "6.12",
			"ros": "1.15",
			"ris": "1.15",
			"rot": "0",
			"rit": "0",
			"rth": "0.07",
			"ers": "0.4",
			"bty": "2.70",
			"btg": "1.92"
		},
		s: {
			"cmode": "spawn",
			"dro": "-1",
			"dri": "1"
		},
		c: {
			"bthold": false,
			"showhit": true
		},
		spawn: [1.5260872249778745, 6.593432852218575],
		rails: [
		[
			[1.945,2.8577], [1.8541,2.9131], [1.7681,2.9605], [1.6851,3.011],
			[1.5943,3.0851], [1.5172,3.1672], [1.449,3.2295], [1.373,3.2844],
			[1.2959,3.3422], [1.2248,3.4075], [1.1611,3.4787], [1.1008,3.5508],
			[1.0371,3.6309], [0.9748,3.714], [0.9141,3.7941], [0.8499,3.8667],
			[0.7891,3.9424], [0.7358,4.0195], [0.6869,4.1041], [0.6355,4.2064],
			[0.5955,4.2954], [0.551,4.3814], [0.5036,4.4719], [0.4735,4.5663],
			[0.4572,4.6612], [0.4483,4.7591], [0.4453,4.8585], [0.4507,4.9549],
			[0.4611,5.0587], [0.47,5.1596], [0.473,5.2604], [0.4685,5.3751],
			[0.467,5.476], [0.467,5.5739], [0.467,5.6732], [0.467,5.7687],
			[0.467,5.8636], [0.467,5.9585], [0.4685,6.0534], [0.4725,6.1493],
			[0.4651,6.2532], [0.4591,6.3659], [0.4577,6.4831], [0.4527,6.5958],
			[0.4512,6.7041], [0.4512,6.8049], [0.4512,6.8998], [0.4527,6.9943],
			[0.4661,7.0847], [0.4779,7.1797], [0.4853,7.279], [0.4972,7.374],
			[0.5135,7.4644], [0.5401,7.5534], [0.5727,7.6424], [0.5984,7.7314],
			[0.631,7.8204], [0.6696,7.9064], [0.714,7.988], [0.7669,8.0656],
			[0.8247,8.1427], [0.8899,8.2199], [0.961,8.2925], [1.0311,8.3548],
			[1.0934,8.4275], [1.1615,8.4898], [1.2401,8.5343], [1.3231,8.5704],
			[1.4105,8.6015], [1.5024,8.6253], [1.5972,8.6445], [1.6916,8.6678],
			[1.782,8.6915], [1.8709,8.7152], [1.9598,8.7375], [2.0487,8.7563],
			[2.1376,8.7785], [2.2295,8.7933], [2.3228,8.8022], [2.4127,8.8181],
			[2.5061,8.827], [2.6039,8.8299], [2.7062,8.8314], [2.8133,8.8364],
			[2.9289,8.8378], [3.0475,8.8378], [3.1601,8.8364], [3.2569,8.8309],
			[3.3518,8.825], [3.4466,8.8161], [3.5444,8.8042], [3.6491,8.7929],
			[3.7469,8.7854], [3.8447,8.7736], [3.9425,8.7543], [4.0334,8.7301],
			[4.1312,8.6974], [4.2261,8.6648], [4.315,8.6366], [4.4059,8.6104],
			[4.5126,8.5689], [4.6163,8.5274], [4.7111,8.4903], [4.806,8.4497],
			[4.9008,8.4127], [4.9927,8.3652], [5.0801,8.3059], [5.1626,8.2465],
			[5.2367,8.1872], [5.3019,8.122], [5.3567,8.0478], [5.3992,7.9657],
			[5.4363,7.8827], [5.4659,7.7967], [5.4881,7.7077], [5.5059,7.6182],
			[5.5193,7.5247], [5.5252,7.4773]
		],
		[
			[4.8771,8.4028], [4.9665,8.3336], [5.0391,8.2742], [5.1073,8.2119],
			[5.1725,8.1422], [5.2367,8.0612], [5.293,7.9825], [5.3434,7.9025],
			[5.3893,7.8194], [5.4313,7.7358], [5.4728,7.6483], [5.5025,7.5593],
			[5.5188,7.4689], [5.5296,7.3744], [5.5281,7.2795], [5.5252,7.1846],
			[5.5237,7.0897], [5.5178,6.9943], [5.5074,6.8949], [5.4985,6.797],
			[5.4955,6.7021], [5.5,6.6072], [5.5015,6.5122], [5.4867,6.3956],
			[5.4837,6.3036], [5.4955,6.2042], [5.5064,6.1083], [5.5094,6.0089],
			[5.5064,5.9081], [5.502,5.8057], [5.503,5.6995], [5.5163,5.5927],
			[5.5281,5.4888], [5.5326,5.3895], [5.5331,5.2936], [5.5331,5.1942],
			[5.5331,5.0933], [5.5316,4.991], [5.5247,4.8862], [5.5054,4.7927],
			[5.4847,4.7038], [5.4684,4.6133], [5.456,4.5188], [5.4442,4.4239],
			[5.4294,4.326], [5.4056,4.2296], [5.3661,4.1451], [5.3246,4.062],
			[5.2802,3.9819], [5.2283,3.9078], [5.1592,3.8361], [5.1537,3.8307]
		],
		[
			[4.0631,2.8735], [4.152,2.9032], [4.2527,2.9388], [4.3446,2.9744],
			[4.4281,3.0115], [4.5066,3.0604], [4.5807,3.1168], [4.6519,3.1776],
			[4.723,3.2428], [4.7941,3.3125], [4.8623,3.3808], [4.929,3.449],
			[4.9986,3.5246], [5.0609,3.5973], [5.1142,3.6715], [5.1587,3.7501],
			[5.1957,3.8326], [5.2357,3.9157], [5.2772,3.9988], [5.3118,4.068]
		],
		[
			[5.5173,3.7199], [5.5222,3.626], [5.5281,3.5222], [5.5341,3.4272],
			[5.5385,3.3318], [5.5311,3.2324], [5.5193,3.1316], [5.5044,3.0293],
			[5.4827,2.9239], [5.4679,2.8261], [5.459,2.7282], [5.4471,2.6303],
			[5.42,2.5398], [5.3948,2.4464], [5.3711,2.3485], [5.3444,2.2521],
			[5.3093,2.1675], [5.2693,2.0845], [5.2189,1.9984], [5.1537,1.908],
			[5.0742,1.8155], [5.0045,1.7384], [4.9334,1.6672], [4.8623,1.5945],
			[4.8065,1.5184], [4.7487,1.4457], [4.6894,1.3745], [4.6242,1.3063],
			[4.5427,1.247], [4.4553,1.1965], [4.3664,1.1402], [4.2774,1.0734],
			[4.1895,1.0037], [4.1095,0.9414], [4.0324,0.888], [3.9554,0.8361],
			[3.8783,0.7724], [3.8013,0.7071], [3.7242,0.6478], [3.6457,0.5988],
			[3.5632,0.5613], [3.4802,0.5212], [3.4387,0.5004]
		],
		[
			[2.6009,0.5004], [2.5046,0.543], [2.4261,0.5875], [2.3431,0.6349],
			[2.2571,0.6824], [2.1786,0.7298], [2.0971,0.7773], [2.0171,0.8277],
			[1.94,0.8796], [1.8625,0.9276], [1.781,0.9751], [1.7009,1.0255],
			[1.6239,1.0804], [1.5473,1.1402], [1.4747,1.2084], [1.4036,1.2766],
			[1.3339,1.3434], [1.2677,1.4131], [1.1981,1.4754], [1.121,1.5377],
			[1.0425,1.6029], [0.9773,1.6692], [0.9254,1.7433], [0.8632,1.8353],
			[0.7921,1.9347], [0.7377,2.0148], [0.6933,2.0963], [0.6518,2.1794],
			[0.6133,2.2639], [0.5831,2.3524], [0.5579,2.4414], [0.5313,2.5334],
			[0.5016,2.6313], [0.473,2.7361], [0.4522,2.834], [0.4344,2.9289],
			[0.4211,3.0253], [0.4196,3.1252], [0.4196,3.2216], [0.4226,3.3165],
			[0.4226,3.4129], [0.4092,3.5128], [0.4137,3.6092], [0.4196,3.6566]
		]
		]
	};

	root.SX_HEAD = HEAD;
	root.SX_ROOM = ROOM;
}(typeof window !== 'undefined' ? window : this));
