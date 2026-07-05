<?php
/**
 * GS Star Rating - Helper functions
 * Prefix: GSSR_
 */

if (!defined('IN_GS')) die('Direct access not allowed.');

/**
 * Returns the plugin's global default settings, merged with anything
 * saved in the settings table. Called by both the shortcode and the
 * template function so behavior never diverges.
 */
function GSSR_get_settings() {
	static $cache = null;
	if ($cache !== null) return $cache;

	$defaults = array(
		'scale'		=> 5,	  // number of stars
		'size'		 => 's',	// s | m | l
		'style'		=> '1',	// animation style 1 | 2 | 3 | 4 | 5 | 6
		'half_stars'   => 1,	  // 1 = on, 0 = off
		'cooldown_hrs' => 24,	 // hours before a re-rate is allowed
		'front_lang'   => '',	 // '' = automatic (follow site/admin language)
		'star_icon'	=> 'flat', // flat | gradient
		'thumb_icon'   => 'flat', // flat | gradient
	);

	$db = GSSR_get_db();
	$stmt = $db->query("SELECT key, value FROM settings");
	$saved = array();
	if ($stmt) {
		foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$saved[$row['key']] = $row['value'];
		}
	}

	$cache = array_merge($defaults, $saved);
	// Normalize types
	$cache['scale']		= (int)$cache['scale'];
	$cache['half_stars']   = (int)$cache['half_stars'];
	$cache['cooldown_hrs'] = (int)$cache['cooldown_hrs'];

	return $cache;
}

function GSSR_save_setting($key, $value) {
	$db = GSSR_get_db();
	$stmt = $db->prepare("INSERT INTO settings (key, value) VALUES (?, ?)
		ON CONFLICT(key) DO UPDATE SET value = excluded.value");
	$stmt->execute(array($key, $value));
}

/**
 * Parses attributes out of the shortcode tag or an args array passed to
 * the template function, falling back to global settings for anything
 * not explicitly set. This is the single source of truth for both
 * entry points.
 *
 * $raw can be:
 *   - a string of attrs like ' size="l" style="2"' (from shortcode regex)
 *   - an assoc array like ['size' => 'l'] (from template function)
 * $type is 'star' or 'thumb' - selects which icon-style default applies.
 */
function GSSR_parse_args($raw, $type = 'star') {
	$settings = GSSR_get_settings();
	$iconDefault = $type === 'thumb' ? $settings['thumb_icon'] : $settings['star_icon'];
	$args = array(
		'scale' => $settings['scale'],
		'size'  => $settings['size'],
		'style' => $settings['style'],
		'icon'  => $iconDefault,
	);

	$incoming = array();
	if (is_array($raw)) {
		$incoming = $raw;
	} elseif (is_string($raw) && trim($raw) !== '') {
		// Parse key="value" pairs
		if (preg_match_all('/(\w+)\s*=\s*"([^"]*)"/', $raw, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$incoming[$m[1]] = $m[2];
			}
		}
	}

	if (isset($incoming['size']) && in_array($incoming['size'], array('s', 'm', 'l'))) {
		$args['size'] = $incoming['size'];
	}
	if (isset($incoming['style']) && in_array((string)$incoming['style'], array('1', '2', '3', '4', '5', '6'))) {
		$args['style'] = (string)$incoming['style'];
	}
	if (isset($incoming['scale']) && (int)$incoming['scale'] > 0) {
		$args['scale'] = (int)$incoming['scale'];
	}
	if (isset($incoming['icon']) && in_array($incoming['icon'], array('flat', 'gradient'))) {
		$args['icon'] = $incoming['icon'];
	}

	return $args;
}

/**
 * Best-effort anonymous voter identity. Combines a salted IP hash with a
 * client-supplied token (stored client-side in localStorage) so a single
 * vote per object can be tracked and later overwritten without requiring
 * an account. Neither signal alone is reliable (shared IPs, cleared
 * storage) but together they're a reasonable deterrent for this use case.
 */
function GSSR_get_ip_hash() {
	$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
	// Respect a trusted proxy header only if you explicitly configure one;
	// left as REMOTE_ADDR here to avoid trusting spoofable headers by default.
	return hash('sha256', $ip . GSSR_get_salt());
}

/**
 * Generated automatically on first use (using GS's own generate_salt(),
 * confirmed in template_functions.php) and stored in the settings
 * table, rather than requiring a developer to hand-edit a constant in
 * the plugin file - a normal admin user would never find that. See the
 * "Anti-spam salt" section on the Settings tab for the regenerate
 * option. Queried directly rather than through GSSR_get_settings()'s
 * cache, so a freshly-generated or regenerated value is always current
 * within the same request.
 */
function GSSR_get_salt() {
	$db = GSSR_get_db();
	$stmt = $db->prepare("SELECT value FROM settings WHERE key = 'ip_salt'");
	$stmt->execute();
	$salt = $stmt->fetchColumn();
	if ($salt) return $salt;

	$salt = GSSR_generate_salt();
	GSSR_save_setting('ip_salt', $salt);
	GSSR_save_setting('ip_salt_updated_at', time());
	return $salt;
}

function GSSR_generate_salt() {
	return function_exists('generate_salt') ? generate_salt() : bin2hex(random_bytes(16));
}

/**
 * Escapes a value for safe HTML attribute output.
 */
function GSSR_esc($str) {
	return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

/**
 * Lists locale codes with a lang file actually present, e.g. ['en_US',
 * 'es_ES']. Used to populate the front-end language picker in Settings -
 * only offering languages that were actually translated.
 */
function GSSR_available_locales() {
	$files = glob(GSSR_SUPPORT_DIR . '/lang/*.php');
	$locales = array();
	foreach ($files as $file) {
		$locales[] = basename($file, '.php');
	}
	sort($locales);
	return $locales;
}
