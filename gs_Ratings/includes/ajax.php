<?php
/**
 * GS Star Rating - AJAX handler
 *
 * Handles vote submission from the front-end widget. Hooked via
 * 'index-pretemplate' (see gs_Ratings.php).
 */

if (!defined('IN_GS')) die('Direct access not allowed.');

function GSSR_is_valid_id($id) {
	// Restrict IDs to safe characters and reasonable length (1-128 chars)
	return (bool)preg_match('/^[a-zA-Z0-9_\-\.]{1,128}$/', $id);
}

function GSSR_is_valid_token($token) {
	// Restrict tokens to standard hex/base64-safe strings (1-64 chars)
	return (bool)preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $token);
}

function GSSR_handle_ajax() {
	if (empty($_REQUEST['gssr_action'])) return;

	header('Content-Type: application/json; charset=utf-8');

	$action = (string)$_REQUEST['gssr_action'];

	if ($action === 'submit') {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			echo json_encode(array('error' => 'method_not_allowed'));
			exit;
		}
		GSSR_ajax_submit();
	} elseif ($action === 'submit_updown') {
		if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
			http_response_code(405);
			echo json_encode(array('error' => 'method_not_allowed'));
			exit;
		}
		GSSR_ajax_submit_updown();
	} elseif ($action === 'render_widgets') {
		GSSR_ajax_render_widgets();
	} else {
		http_response_code(400);
		echo json_encode(array('error' => 'unknown_action'));
	}
	exit;
}

/**
 * Renders widget markup for a batch of object IDs on demand.
 */
function GSSR_ajax_render_widgets() {
	$type = (isset($_REQUEST['type']) && $_REQUEST['type'] === 'updown') ? 'updown' : 'rating';
	$idsRaw = isset($_REQUEST['ids']) ? (string)$_REQUEST['ids'] : '';
	$ids = array_filter(array_map('trim', explode(',', $idsRaw)));

	// Limit batch rendering to 50 items per request to mitigate resource exhaustion
	$ids = array_slice($ids, 0, 50);

	$html = array();
	foreach ($ids as $id) {
		if (GSSR_is_valid_id($id)) {
			$html[$id] = ($type === 'updown') ? GSSR_render_updown($id) : GSSR_render_rating($id);
		}
	}

	echo json_encode(array('ok' => true, 'type' => $type, 'html' => $html));
}

function GSSR_ajax_submit() {
	$objectId = isset($_POST['object_id']) ? trim($_POST['object_id']) : '';
	$rating = isset($_POST['rating']) ? (float)$_POST['rating'] : 0;
	$clientToken = isset($_POST['client_token']) ? trim($_POST['client_token']) : '';

	$settings = GSSR_get_settings();

	if (
		!GSSR_is_valid_id($objectId) || 
		!GSSR_is_valid_token($clientToken) || 
		$rating <= 0 || 
		$rating > (float)$settings['scale']
	) {
		http_response_code(400);
		echo json_encode(array('error' => 'invalid_input'));
		return;
	}

	// Round to nearest half if half-stars enabled, else nearest whole.
	$step = !empty($settings['half_stars']) ? 0.5 : 1.0;
	$rating = round($rating / $step) * $step;

	$db = GSSR_get_db();
	$ipHash = GSSR_get_ip_hash();
	$now = time();
	$cooldownSeconds = max(0, (int)$settings['cooldown_hrs']) * 3600;

	// Check for an existing vote from this token on this object.
	$stmt = $db->prepare("SELECT rating, updated_at FROM ratings WHERE object_id = ? AND client_token = ?");
	$stmt->execute(array($objectId, $clientToken));
	$existing = $stmt->fetch(PDO::FETCH_ASSOC);

	if (!$existing) {
		// New voter identity for this object - check IP hash.
		$stmt = $db->prepare("SELECT updated_at FROM ratings WHERE object_id = ? AND ip_hash = ? ORDER BY updated_at DESC LIMIT 1");
		$stmt->execute(array($objectId, $ipHash));
		$ipRow = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($ipRow && ($now - (int)$ipRow['updated_at']) < $cooldownSeconds) {
			http_response_code(429);
			echo json_encode(array('error' => 'cooldown', 'message' => i18n_r('gs_Ratings/lang_Cooldown_Network')));
			return;
		}
	}

	$stmt = $db->prepare("
		INSERT INTO ratings (object_id, rating, ip_hash, client_token, created_at, updated_at)
		VALUES (?, ?, ?, ?, ?, ?)
		ON CONFLICT(object_id, client_token) DO UPDATE SET
			rating = excluded.rating,
			ip_hash = excluded.ip_hash,
			updated_at = excluded.updated_at
	");
	$stmt->execute(array($objectId, $rating, $ipHash, $clientToken, $now, $now));

	GSSR_ajax_fetch($objectId, $rating);
}

function GSSR_ajax_submit_updown() {
	$objectId = isset($_POST['object_id']) ? trim($_POST['object_id']) : '';
	$vote = isset($_POST['vote']) ? (int)$_POST['vote'] : 0;
	$clientToken = isset($_POST['client_token']) ? trim($_POST['client_token']) : '';

	if (!GSSR_is_valid_id($objectId) || !GSSR_is_valid_token($clientToken) || ($vote !== 1 && $vote !== -1)) {
		http_response_code(400);
		echo json_encode(array('error' => 'invalid_input'));
		return;
	}

	$settings = GSSR_get_settings();
	$db = GSSR_get_db();
	$ipHash = GSSR_get_ip_hash();
	$now = time();
	$cooldownSeconds = max(0, (int)$settings['cooldown_hrs']) * 3600;

	$stmt = $db->prepare("SELECT vote FROM updown_votes WHERE object_id = ? AND client_token = ?");
	$stmt->execute(array($objectId, $clientToken));
	$existing = $stmt->fetch(PDO::FETCH_ASSOC);

	if (!$existing && $cooldownSeconds > 0) {
		$stmt = $db->prepare("SELECT updated_at FROM updown_votes WHERE object_id = ? AND ip_hash = ? ORDER BY updated_at DESC LIMIT 1");
		$stmt->execute(array($objectId, $ipHash));
		$ipRow = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($ipRow && ($now - (int)$ipRow['updated_at']) < $cooldownSeconds) {
			http_response_code(429);
			echo json_encode(array('error' => 'cooldown', 'message' => i18n_r('gs_Ratings/lang_Cooldown_Network')));
			return;
		}
	}

	$stmt = $db->prepare("
		INSERT INTO updown_votes (object_id, vote, ip_hash, client_token, created_at, updated_at)
		VALUES (?, ?, ?, ?, ?, ?)
		ON CONFLICT(object_id, client_token) DO UPDATE SET
			vote = excluded.vote,
			ip_hash = excluded.ip_hash,
			updated_at = excluded.updated_at
	");
	$stmt->execute(array($objectId, $vote, $ipHash, $clientToken, $now, $now));

	GSSR_ajax_fetch_updown($objectId, $vote);
}

function GSSR_ajax_fetch_updown($objectId = null, $userVote = null) {
	$objectId = $objectId ?: ($_GET['object_id'] ?? '');
	if (!GSSR_is_valid_id($objectId)) {
		http_response_code(400);
		echo json_encode(array('error' => 'invalid_input'));
		return;
	}

	$db = GSSR_get_db();
	$stmt = $db->prepare("SELECT SUM(vote = 1) as up, SUM(vote = -1) as down FROM updown_votes WHERE object_id = ?");
	$stmt->execute(array($objectId));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);

	echo json_encode(array(
		'object_id' => $objectId,
		'up'        => $row ? (int)$row['up'] : 0,
		'down'      => $row ? (int)$row['down'] : 0,
		'user_vote' => $userVote,
	));
}

function GSSR_ajax_fetch($objectId = null, $userRating = null) {
	$objectId = $objectId ?: ($_GET['object_id'] ?? '');
	if (!GSSR_is_valid_id($objectId)) {
		http_response_code(400);
		echo json_encode(array('error' => 'invalid_input'));
		return;
	}

	$db = GSSR_get_db();
	$stmt = $db->prepare("SELECT AVG(rating) as avg, COUNT(*) as votes FROM ratings WHERE object_id = ?");
	$stmt->execute(array($objectId));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);

	echo json_encode(array(
		'object_id'   => $objectId,
		'avg'         => $row && $row['votes'] > 0 ? round((float)$row['avg'], 2) : 0,
		'votes'       => $row ? (int)$row['votes'] : 0,
		'user_rating' => $userRating,
	));
}
