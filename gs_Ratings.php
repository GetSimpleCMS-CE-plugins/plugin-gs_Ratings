<?php

if (!defined('IN_GS')) die('Direct access not allowed.');
/*
Plugin Name: GS Ratings
Description: Add star ratings and thumbs up/down votes to any element via shortcodes or template tags. No login required; anonymous votes are deduped by IP + client token with a configurable cooldown.
Version: 1.1
Author: risingisland
Author URI: https://ko-fi.com/ericmontgomery
Requires: 3.3
*/

define('GSSR_SLUG', basename(__FILE__, '.php'));
define('GSSR_PLUGIN_DIR', dirname(__FILE__));
define('GSSR_SUPPORT_DIR', GSSR_PLUGIN_DIR . '/' . GSSR_SLUG);
define('GSSR_DB_PATH', GSDATAOTHERPATH . GSSR_SLUG . '.db');
define('GSSR_ASSETS_URL', $SITEURL . 'plugins/' . GSSR_SLUG . '/assets');

// Change this in production - used to salt IP hashes for anonymous dedup.
define('GSSR_SALT', 'change-this-to-a-random-string');

require_once GSSR_SUPPORT_DIR . '/includes/helpers.php';
require_once GSSR_SUPPORT_DIR . '/includes/render.php';
require_once GSSR_SUPPORT_DIR . '/includes/ajax.php';

// ─────────────────────────────────────────────────────────────────────────
// DATABASE
// ─────────────────────────────────────────────────────────────────────────

function GSSR_get_db() {
    static $db = null;
    if ($db !== null) return $db;

    $db = new PDO('sqlite:' . GSSR_DB_PATH);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA journal_mode = WAL;');
	
    GSSR_ensure_schema($db);

    return $db;
}

function GSSR_ensure_schema($db) {
    $db->exec("
        CREATE TABLE IF NOT EXISTS ratings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            object_id TEXT NOT NULL,
            rating REAL NOT NULL,
            ip_hash TEXT NOT NULL,
            client_token TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL,
            UNIQUE(object_id, client_token)
        );
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_object ON ratings(object_id);");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_ip_dedup ON ratings(object_id, ip_hash);");

    $db->exec("
        CREATE TABLE IF NOT EXISTS updown_votes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            object_id TEXT NOT NULL,
            vote INTEGER NOT NULL,
            ip_hash TEXT NOT NULL,
            client_token TEXT NOT NULL,
            created_at INTEGER NOT NULL,
            updated_at INTEGER NOT NULL,
            UNIQUE(object_id, client_token)
        );
    ");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_updown_object ON updown_votes(object_id);");
    $db->exec("CREATE INDEX IF NOT EXISTS idx_updown_ip_dedup ON updown_votes(object_id, ip_hash);");

    $db->exec("
        CREATE TABLE IF NOT EXISTS settings (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL
        );
    ");
}

// --- Language ------------------------------------------------------------
if (!is_frontend()) {
    i18n_merge('gs_Ratings') || i18n_merge('gs_Ratings', 'en_US');
} else {
    $gssr_front_lang = GSSR_get_settings()['front_lang'];
    if ($gssr_front_lang !== '' && in_array($gssr_front_lang, GSSR_available_locales())) {
        i18n_merge('gs_Ratings', $gssr_front_lang) || i18n_merge('gs_Ratings', 'en_US');
    } else {
        i18n_merge('gs_Ratings') || i18n_merge('gs_Ratings', 'en_US');
    }
}

// --- Bootstrap ------------------------------------------------------------
register_plugin(
    GSSR_SLUG,
    i18n_r('gs_Ratings/lang_Menu_Title'),
    '1.1',
    'risingisland',
    'https://ko-fi.com/ericmontgomery',
    i18n_r('gs_Ratings/lang_Description'),
    'pages',
    'GSSR_admin_page'
);

// --- Admin menu + admin-only styles --------------------------------------
add_action('pages-sidebar', 'createSideMenu', array(
    GSSR_SLUG,
    i18n_r('gs_Ratings/lang_Menu_Title') . ' <svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="18" height="18" viewBox="0 0 14 14"><path d="M0 0h14v14H0z" fill="none"/><g fill="none"><path fill="#2859c5" d="M7.098 3C3.934-.882.593 1.876.548 4.85c0 4.428 5.298 8.062 6.55 8.062s6.55-3.634 6.55-8.062C13.604 1.876 10.263-.882 7.098 3"/><path fill="#ffaf21" fill-rule="evenodd" d="M.549 4.85C.593 1.876 3.934-.882 7.099 3c3.164-3.882 6.505-1.124 6.549 1.85 0 4.428-5.298 8.062-6.55 8.062-.977 0-4.416-2.212-5.88-5.287h1.93a.63.63 0 0 0 .483-.228L4.8 5.973l1.832 2.93a.625.625 0 0 0 1.013.065l1.533-1.867h1.425a.625.625 0 1 0 0-1.25h-1.72a.63.63 0 0 0-.483.228L7.23 7.503l-1.833-2.93a.625.625 0 0 0-1.013-.065L2.853 6.375h-2.1A6 6 0 0 1 .55 4.85Z" clip-rule="evenodd"/></g></svg>',
    '?id=' . GSSR_SLUG
));

// --- AJAX intercept -----------------------------------------------------
add_action('index-pretemplate', 'GSSR_handle_ajax');

// --- Shortcode support ------------------------------------------------
add_filter('content', 'GSSR_shortcode_filter');

// --- Front-end assets ---------------------------------------------------
register_style('gssr-css', GSSR_ASSETS_URL . '/css/gs_Ratings.css', '1.0', 'screen');
queue_style('gssr-css', GSFRONT);

register_script('gssr-js', GSSR_ASSETS_URL . '/js/gs_Ratings.js', '1.0', TRUE);
queue_script('gssr-js', GSFRONT);

if (isset($_GET['id']) && $_GET['id'] === GSSR_SLUG) {
    register_style('gssr-admin-css', GSSR_ASSETS_URL . '/css/gs_Ratings-admin.css', '1.0', 'screen');
    queue_style('gssr-admin-css', GSBACK);
}

// ─────────────────────────────────────────────────────────────────────────
// ADMIN PAGE  (rendered inside GS chrome by GS itself via register_plugin)
// ─────────────────────────────────────────────────────────────────────────

// Small polyfills in case this GS install's admin theme doesn't define these.
if (!function_exists('selected')) {
    function selected($a, $b) { if ((string)$a === (string)$b) echo ' selected'; }
}
if (!function_exists('checked')) {
    function checked($a, $b) { if ((string)$a === (string)$b) echo ' checked'; }
}
if (!function_exists('esc_js_string')) {
    function esc_js_string($str) { return addslashes((string)$str); }
}

function GSSR_admin_page() {
    $db = GSSR_get_db();
    $tab = isset($_GET['tab']) ? $_GET['tab'] : 'ratings';
    $msg = '';

    // --- Handle POST actions (Settings save / Reset votes) -----------------
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gssr_nonce'])) {

        if (isset($_POST['gssr_save_settings'])) {
            GSSR_save_setting('scale', max(1, (int)$_POST['scale']));
            GSSR_save_setting('size', in_array($_POST['size'], array('s','m','l')) ? $_POST['size'] : 's');
            GSSR_save_setting('style', in_array($_POST['style'], array('1','2','3','4','5','6')) ? $_POST['style'] : '1');
            GSSR_save_setting('half_stars', isset($_POST['half_stars']) ? 1 : 0);
            GSSR_save_setting('cooldown_hrs', max(0, (int)$_POST['cooldown_hrs']));

            $postedLang = isset($_POST['front_lang']) ? $_POST['front_lang'] : '';
            GSSR_save_setting('front_lang', ($postedLang === '' || in_array($postedLang, GSSR_available_locales())) ? $postedLang : '');

            GSSR_save_setting('star_icon', in_array($_POST['star_icon'], array('flat','gradient')) ? $_POST['star_icon'] : 'flat');
            GSSR_save_setting('thumb_icon', in_array($_POST['thumb_icon'], array('flat','gradient')) ? $_POST['thumb_icon'] : 'flat');

            $msg = 'saved';
        }

        if (isset($_POST['gssr_reset_object']) && isset($_POST['object_id'])) {
            $stmt = $db->prepare("DELETE FROM ratings WHERE object_id = ?");
            $stmt->execute(array($_POST['object_id']));

            $msg = 'reset';
        }

        if (isset($_POST['gssr_reset_updown_object']) && isset($_POST['object_id'])) {
            $stmt = $db->prepare("DELETE FROM updown_votes WHERE object_id = ?");
            $stmt->execute(array($_POST['object_id']));

            $msg = 'reset';
        }
    }

    $settings = GSSR_get_settings();
    $locales = GSSR_available_locales();
    ?>

    <div class="gssr-admin-wrap">
		<header style="padding:10px 0 14px;">
			<h3><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="22" height="22" viewBox="0 0 14 14"><path d="M0 0h14v14H0z" fill="none"/><g fill="none"><path fill="#2859c5" d="M7.098 3C3.934-.882.593 1.876.548 4.85c0 4.428 5.298 8.062 6.55 8.062s6.55-3.634 6.55-8.062C13.604 1.876 10.263-.882 7.098 3"/><path fill="#ffaf21" fill-rule="evenodd" d="M.549 4.85C.593 1.876 3.934-.882 7.099 3c3.164-3.882 6.505-1.124 6.549 1.85 0 4.428-5.298 8.062-6.55 8.062-.977 0-4.416-2.212-5.88-5.287h1.93a.63.63 0 0 0 .483-.228L4.8 5.973l1.832 2.93a.625.625 0 0 0 1.013.065l1.533-1.867h1.425a.625.625 0 1 0 0-1.25h-1.72a.63.63 0 0 0-.483.228L7.23 7.503l-1.833-2.93a.625.625 0 0 0-1.013-.065L2.853 6.375h-2.1A6 6 0 0 1 .55 4.85Z" clip-rule="evenodd"/></g></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Page_Title')); ?></h3>
			<p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Description')); ?></p>
			<hr class="style-one">
		</header>

        <?php if ($msg === 'saved'): ?>
            <p class="gssr-flash gssr-flash-success"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Settings_Saved')); ?></p>
        <?php elseif ($msg === 'reset'): ?>
            <p class="gssr-flash gssr-flash-success"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Reset_Done')); ?></p>
        <?php endif; ?>

        <div class="gssr-tabs">
            <a href="?id=gs_Ratings&tab=ratings" class="<?php echo $tab === 'ratings' ? 'active' : ''; ?>"><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="currentColor" fill-rule="evenodd" d="M7 0h10v1.5h5V24H2V1.5h5zm12.5 4H17v1.5H7V4H4.5v17.5h15zm-8 6.25-1-1.333-1 1.333-1.125 1.5H6.5v2.5h3.125l.375-.5.5-.667 2 2.667 1 1.333 1-1.333 1.125-1.5H17.5v-2.5h-3.125l-.375.5-.5.667z" clip-rule="evenodd"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Tab_Ratings')); ?></a>
            <a href="?id=gs_Ratings&tab=settings" class="<?php echo $tab === 'settings' ? 'active' : ''; ?>"><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="currentColor" d="m21.16 7.86-1-1.73a1.997 1.997 0 0 0-2.73-.73l-.53.31c-.58-.46-1.22-.83-1.9-1.11V4c0-1.1-.9-2-2-2h-2c-1.1 0-2 .9-2 2v.6c-.67.28-1.31.66-1.9 1.11l-.53-.31c-.96-.55-2.18-.22-2.73.73l-1 1.73c-.55.96-.22 2.18.73 2.73l.5.29c-.05.37-.08.74-.08 1.11s.03.74.08 1.11l-.5.29c-.96.55-1.28 1.78-.73 2.73l1 1.73c.55.95 1.78 1.28 2.73.73l.53-.31c.58.46 1.22.83 1.9 1.11v.6c0 1.1.9 2 2 2h2c1.1 0 2-.9 2-2v-.6a8.7 8.7 0 0 0 1.9-1.11l.53.31c.96.55 2.18.22 2.73-.73l1-1.73c.55-.96.22-2.18-.73-2.73l-.5-.29c.05-.37.08-.74.08-1.11s-.03-.74-.08-1.11l.5-.29c.96-.55 1.28-1.78.73-2.73M12 16c-2.21 0-4-1.79-4-4s1.79-4 4-4 4 1.79 4 4-1.79 4-4 4"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Tab_Settings')); ?></a>
            <a href="?id=gs_Ratings&tab=usage" class="<?php echo $tab === 'usage' ? 'active' : ''; ?>"><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="currentColor" d="M12.838 17.638q.362-.363.362-.888t-.362-.888-.888-.362-.887.363-.363.887.363.888.887.362.888-.363M12 22q-2.075 0-3.9-.788t-3.175-2.137T2.788 15.9 2 12t.788-3.9 2.137-3.175T8.1 2.788 12 2t3.9.788 3.175 2.137T21.213 8.1 22 12t-.788 3.9-2.137 3.175-3.175 2.138T12 22m.1-14.3q.625 0 1.088.4t.462 1q0 .55-.337.975t-.763.8q-.575.5-1.012 1.1t-.438 1.35q0 .35.263.588t.612.237q.375 0 .638-.25t.337-.625q.1-.525.45-.937t.75-.788q.575-.55.988-1.2t.412-1.45q0-1.275-1.037-2.087T12.1 6q-.95 0-1.812.4T8.975 7.625q-.175.3-.112.638t.337.512q.35.2.725.125t.625-.425q.275-.375.688-.575t.862-.2"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Tab_Usage')); ?></a>
        </div>

        <div class="gssr-tab-content">
        <?php if ($tab === 'ratings'): ?>

            <?php
            $stmt = $db->query("
                SELECT object_id, AVG(rating) as avg, COUNT(*) as votes, MAX(updated_at) as last_vote
                FROM ratings
                GROUP BY object_id
                ORDER BY last_vote DESC
            ");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            ?>
			
			<h2><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="#ffaf21" d="M9.153 5.408C10.42 3.136 11.053 2 12 2s1.58 1.136 2.847 3.408l.328.588c.36.646.54.969.82 1.182s.63.292 1.33.45l.636.144c2.46.557 3.689.835 3.982 1.776.292.94-.546 1.921-2.223 3.882l-.434.507c-.476.557-.715.836-.822 1.18-.107.345-.071.717.001 1.46l.066.677c.253 2.617.38 3.925-.386 4.506s-1.918.051-4.22-1.009l-.597-.274c-.654-.302-.981-.452-1.328-.452s-.674.15-1.328.452l-.596.274c-2.303 1.06-3.455 1.59-4.22 1.01-.767-.582-.64-1.89-.387-4.507l.066-.676c.072-.744.108-1.116 0-1.46-.106-.345-.345-.624-.821-1.18l-.434-.508c-1.677-1.96-2.515-2.941-2.223-3.882S3.58 8.328 6.04 7.772l.636-.144c.699-.158 1.048-.237 1.329-.45s.46-.536.82-1.182z"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Star_Ratings')); ?></h2>
            <?php if (empty($rows)): ?>
                <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_No_Ratings')); ?></p>
            <?php else: ?>
            <table class="gssr-table">
                <thead>
                    <tr>
                        <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Col_ObjectId')); ?></th>
                        <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Col_AvgRating')); ?></th>
                        <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Col_Votes')); ?></th>
                        <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Col_LastRated')); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?php echo GSSR_esc($row['object_id']); ?></td>
                        <td><?php echo GSSR_esc(round($row['avg'], 2)); ?></td>
                        <td><?php echo (int)$row['votes']; ?></td>
                        <td><?php echo GSSR_esc(date('Y-m-d H:i', (int)$row['last_vote'])); ?></td>
                        <td>
                            <form method="post" action="?id=gs_Ratings&tab=ratings" onsubmit="return confirm('<?php echo esc_js_string(i18n_r('gs_Ratings/lang_Reset_Confirm')); ?>');">
                                <input type="hidden" name="gssr_nonce" value="1">
                                <input type="hidden" name="object_id" value="<?php echo GSSR_esc($row['object_id']); ?>">
                                <button type="submit" name="gssr_reset_object" class="gssr-btn-reset"><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1em" height="1em" viewBox="0 0 32 32"><path d="M0 0h32v32H0z" fill="none"/><path fill="currentColor" d="M18 28A12 12 0 1 0 6 16v6.2l-3.6-3.6L1 20l6 6l6-6l-1.4-1.4L8 22.2V16a10 10 0 1 1 10 10Z"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Reset')); ?></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

            <?php
            $stmtU = $db->query("
                SELECT object_id, SUM(vote = 1) as up, SUM(vote = -1) as down, MAX(updated_at) as last_vote
                FROM updown_votes
                GROUP BY object_id
                ORDER BY last_vote DESC
            ");
            $updownRows = $stmtU->fetchAll(PDO::FETCH_ASSOC);
            ?>
            <?php if (!empty($updownRows)): ?>
            <h2><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="#2859c5" d="M23 10a2 2 0 0 0-2-2h-6.32l.96-4.57c.02-.1.03-.21.03-.32 0-.41-.17-.79-.44-1.06L14.17 1 7.59 7.58C7.22 7.95 7 8.45 7 9v10a2 2 0 0 0 2 2h9c.83 0 1.54-.5 1.84-1.22l3.02-7.05c.09-.23.14-.47.14-.73zM1 21h4V9H1z"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Updown_Head')); ?></h2>
            <table class="gssr-table">
                <thead>
                    <tr>
                        <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Col_ObjectId')); ?></th>
                        <th>👍</th>
                        <th>👎</th>
                        <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Col_LastRated')); ?></th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($updownRows as $row): ?>
                    <tr>
                        <td><?php echo GSSR_esc($row['object_id']); ?></td>
                        <td><?php echo (int)$row['up']; ?></td>
                        <td><?php echo (int)$row['down']; ?></td>
                        <td><?php echo GSSR_esc(date('Y-m-d H:i', (int)$row['last_vote'])); ?></td>
                        <td>
                            <form method="post" action="?id=gs_Ratings&tab=ratings" onsubmit="return confirm('<?php echo esc_js_string(i18n_r('gs_Ratings/lang_Reset_Confirm')); ?>');">
                                <input type="hidden" name="gssr_nonce" value="1">
                                <input type="hidden" name="object_id" value="<?php echo GSSR_esc($row['object_id']); ?>">
                                <button type="submit" name="gssr_reset_updown_object" class="gssr-btn-reset"><svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1em" height="1em" viewBox="0 0 32 32"><path d="M0 0h32v32H0z" fill="none"/><path fill="currentColor" d="M18 28A12 12 0 1 0 6 16v6.2l-3.6-3.6L1 20l6 6l6-6l-1.4-1.4L8 22.2V16a10 10 0 1 1 10 10Z"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Reset')); ?></button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>

        <?php elseif ($tab === 'settings'): ?>

            <form method="post" action="?id=gs_Ratings&tab=settings" class="gssr-settings-form">
                <input type="hidden" name="gssr_nonce" value="1">

                <label>
                    <svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><g fill="none" stroke="#2859c5" stroke-width="1.5"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2" opacity=".5"/><circle cx="19" cy="12" r="2"/></g></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Star_Scale')); ?> (3, 5, 10)
                    <input type="number" name="scale" min="1" max="20" value="<?php echo GSSR_esc($settings['scale']); ?>">
                </label>

                <label>
                    <svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="#2859c5" fill-rule="evenodd" d="M12 6V4h8v16h-8v-2H8v-2H4V8h4V6zm2 0h4v12h-4zm-2 2h-2v8h2zm-4 2v4H6v-4z" clip-rule="evenodd"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Default_Size')); ?>
                    <select name="size">
                        <option value="s" <?php selected($settings['size'], 's'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Size_Small')); ?></option>
                        <option value="m" <?php selected($settings['size'], 'm'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Size_Medium')); ?></option>
                        <option value="l" <?php selected($settings['size'], 'l'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Size_Large')); ?></option>
                    </select>
                </label>

                <label>
                    <svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="#2859c5" d="m3.975 19.8-.85-.35q-.775-.325-1.037-1.125t.087-1.575l1.8-3.9zm4 2.2q-.825 0-1.412-.587T5.975 20v-6l2.65 7.35q.075.175.15.338t.2.312zm5.15-.1q-.8.3-1.55-.075t-1.05-1.175l-4.45-12.2q-.3-.8.05-1.562t1.15-1.038l7.55-2.75q.8-.3 1.55.075t1.05 1.175l4.45 12.2q.3.8-.05 1.563t-1.15 1.037zM11.688 9.713q.287-.288.287-.713t-.287-.712T10.975 8t-.712.288T9.975 9t.288.713.712.287.713-.288"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Default_Style')); ?>
                    <select name="style">
                        <option value="1" <?php selected($settings['style'], '1'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Style_1')); ?></option>
                        <option value="2" <?php selected($settings['style'], '2'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Style_2')); ?></option>
                        <option value="3" <?php selected($settings['style'], '3'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Style_3')); ?></option>
                        <option value="4" <?php selected($settings['style'], '4'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Style_4')); ?></option>
                        <option value="5" <?php selected($settings['style'], '5'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Style_5')); ?></option>
                        <option value="6" <?php selected($settings['style'], '6'); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Style_6')); ?></option>
                    </select>
                </label>

                <label>
                    <input type="checkbox" name="half_stars" <?php checked($settings['half_stars'], 1); ?>>
                    <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Allow_Half')); ?>
                </label>

                <label>
                    <svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><path fill="#2859c5" d="M12 20a8 8 0 0 0 8-8 8 8 0 0 0-8-8 8 8 0 0 0-8 8 8 8 0 0 0 8 8m0-18a10 10 0 0 1 10 10 10 10 0 0 1-10 10C6.47 22 2 17.5 2 12A10 10 0 0 1 12 2m.5 5v5.25l4.5 2.67-.75 1.23L11 13V7z"/></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Cooldown_Label')); ?>
                    <input type="number" name="cooldown_hrs" min="0" value="<?php echo GSSR_esc($settings['cooldown_hrs']); ?>">
                </label>
                <p class="gssr-hint"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Cooldown_Hint')); ?></p>

                <label>
                    <svg xmlns="http://www.w3.org/2000/svg" style="vertical-align: middle;" width="1.2em" height="1.2em" viewBox="0 0 24 24"><path d="M0 0h24v24H0z" fill="none"/><g fill="none" stroke="#2859c5" stroke-linecap="round" stroke-width="2"><path stroke-linejoin="round" d="M14 19c3.771 0 5.657 0 6.828-1.172S22 14.771 22 11s0-5.657-1.172-6.828S17.771 3 14 3h-4C6.229 3 4.343 3 3.172 4.172S2 7.229 2 11s0 5.657 1.172 6.828c.653.654 1.528.943 2.828 1.07"/><path d="M14 19c-1.236 0-2.598.5-3.841 1.145-1.998 1.037-2.997 1.556-3.489 1.225s-.399-1.355-.212-3.404L6.5 17.5"/><path stroke-linejoin="round" d="m5.5 13.5 1-2m0 0 1.106-2.211a1 1 0 0 1 1.788 0L10.5 11.5m-4 0h4m0 0 1 2m1-6h1.982V9c0 .5-.496 1.5-1.487 1.5m3.964-3v2m0 0v4m0-4H18.5"/></g></svg> <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Front_Lang')); ?>
                    <select name="front_lang">
                        <option value="" <?php selected($settings['front_lang'], ''); ?>><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Front_Lang_Auto')); ?></option>
                        <?php foreach ($locales as $locale): ?>
                            <option value="<?php echo GSSR_esc($locale); ?>" <?php selected($settings['front_lang'], $locale); ?>><?php echo GSSR_esc($locale); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <p class="gssr-hint"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Front_Lang_Hint')); ?></p>

                <div class="gssr-radio-group">
                    <span class="gssr-radio-group-label"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Star_Icon_Style')); ?></span>
                    <label class="gssr-radio-option">
                        <input type="radio" name="star_icon" value="flat" <?php checked($settings['star_icon'], 'flat'); ?>>
                        <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Icon_Flat')); ?>
                    </label>
                    <label class="gssr-radio-option">
                        <input type="radio" name="star_icon" value="gradient" <?php checked($settings['star_icon'], 'gradient'); ?>>
                        <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Icon_Gradient')); ?>
                    </label>
                </div>

                <div class="gssr-radio-group">
                    <span class="gssr-radio-group-label"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Thumb_Icon_Style')); ?></span>
                    <label class="gssr-radio-option">
                        <input type="radio" name="thumb_icon" value="flat" <?php checked($settings['thumb_icon'], 'flat'); ?>>
                        <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Icon_Flat')); ?>
                    </label>
                    <label class="gssr-radio-option">
                        <input type="radio" name="thumb_icon" value="gradient" <?php checked($settings['thumb_icon'], 'gradient'); ?>>
                        <?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Icon_Gradient')); ?>
                    </label>
                </div>

                <button type="submit" name="gssr_save_settings" class="gssr-btn-primary"><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Save_Settings')); ?></button>
            </form>

        <?php elseif ($tab === 'usage'): ?>

            <h2><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Shortcode_Head')); ?></h2>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Shortcode_Body')); ?></p>
            <pre>{gs-star-rating id="dog-foto"}</pre>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Overrides')); ?></p>
            <pre>{gs-star-rating id="dog-foto" size="l" style="2"}</pre>
			
			<br><hr class="style-one"><br>

            <h2><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Template_Head')); ?></h2>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Template_Body')); ?></p>
            <pre>&lt;?php gs_star_rating('cat-foto'); ?&gt;</pre>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Overrides')); ?></p>
            <pre>&lt;?php gs_star_rating('cat-foto', ['size' =&gt; 'l', 'style' =&gt; '2']); ?&gt;</pre>
			
			<br><hr class="style-one"><br>

            <h2><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Attrs_Head')); ?></h2>
            <table class="gssr-table">
                <thead><tr>
                    <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Attr')); ?></th>
                    <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Values')); ?></th>
                    <th><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_Default')); ?></th>
                </tr></thead>
                <tbody>
                    <tr><td>id</td><td>any unique string (<?php echo i18n_r('gs_Ratings/lang_Usage_Required'); ?>)</td><td>-</td></tr>
                    <tr><td>size</td><td>s, m, l</td><td><?php echo GSSR_esc($settings['size']); ?> (<?php echo i18n_r('gs_Ratings/lang_Tab_Settings'); ?>)</td></tr>
                    <tr><td>style</td><td>1-6</td><td><?php echo GSSR_esc($settings['style']); ?> (<?php echo i18n_r('gs_Ratings/lang_Tab_Settings'); ?>)</td></tr>
                    <tr><td>scale</td><td>any whole number</td><td><?php echo GSSR_esc($settings['scale']); ?> (<?php echo i18n_r('gs_Ratings/lang_Tab_Settings'); ?>)</td></tr>
                    <tr><td>icon</td><td>flat, gradient</td><td><?php echo GSSR_esc($settings['star_icon']); ?> for stars, <?php echo GSSR_esc($settings['thumb_icon']); ?> for thumbs (<?php echo i18n_r('gs_Ratings/lang_Tab_Settings'); ?>)</td></tr>
                </tbody>
            </table>
            <p class="gssr-hint"><?php echo i18n_r('gs_Ratings/lang_Usage_Only_Id_Required'); ?></p>
			
			<br><hr class="style-one"><br>

            <h2><?php echo i18n_r('gs_Ratings/lang_Usage_Notes_Head'); ?></h2>
            <ul>
                <li><?php echo i18n_r('gs_Ratings/lang_Usage_Note_Id'); ?></li>
                <li><?php echo i18n_r('gs_Ratings/lang_Usage_Note_Voting'); ?></li>
            </ul>
			
			<br><hr class="style-one"><br>

            <h2><?php echo i18n_r('gs_Ratings/lang_Usage_Updown_Head'); ?></h2>
            <p><?php echo i18n_r('gs_Ratings/lang_Usage_Updown_Intro'); ?></p>
            <pre>{gs-updown id="dog-foto"}</pre>
            <pre>&lt;?php gs_updown_vote('cat-foto'); ?&gt;</pre>
            <p><?php echo i18n_r('gs_Ratings/lang_Usage_Overrides'); ?></p>
            <pre>{gs-updown id="dog-foto" size="l" style="2"}</pre>
			
			<br><hr class="style-one"><br>

            <h2><?php echo i18n_r('gs_Ratings/lang_Usage_Dynamic_Head'); ?></h2>
            <p><?php echo i18n_r('gs_Ratings/lang_Usage_Dynamic_Intro'); ?></p>
            <pre>&lt;?php gs_star_rating(get_page_slug(false)); ?&gt;</pre>
            <pre>&lt;?php gs_updown_vote(get_page_slug(false)); ?&gt;</pre>
            <p class="gssr-hint"><?php echo i18n_r('gs_Ratings/lang_Usage_Dynamic_Note'); ?></p>
			
			<br><hr class="style-one"><br>
			
            <h2><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_JS_Head')); ?></h2>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_JS_Intro')); ?></p>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_JS_Slot')); ?></p>
            <pre>&lt;div class="gssr-slot" data-id="my-item-id"&gt;&lt;/div&gt;</pre>
            <p><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_JS_Fetch')); ?></p>
            <pre>GSRatings.fetchMany('rating', ['my-item-id', 'another-id']).then(function (html) {
    document.querySelectorAll('.gssr-slot').forEach(function (slot) {
        var id = slot.dataset.id;
        if (html[id]) slot.innerHTML = html[id];
    });
    GSRatings.init();
});</pre>
			
			<br><hr class="style-one"><br>
			
            <p class="gssr-hint"><?php echo i18n_r('gs_Ratings/lang_Usage_JS_Note'); ?></p>

            <h2><?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Usage_References_Head')); ?></h2>
            <ul>
                <li><a href="https://github.com/GetSimpleCMS-CE/GetSimpleCMS-CE/wiki/Plugin-Creation" target="_blank" rel="noopener">Plugin Creation</a></li>
                <li><a href="https://github.com/GetSimpleCMS-CE/GetSimpleCMS-CE/wiki/Plugin-Hooks-&-Filters" target="_blank" rel="noopener">Plugin Hooks &amp; Filters</a></li>
                <li><a href="https://github.com/GetSimpleCMS-CE/GetSimpleCMS-CE/wiki/Plugin-functions" target="_blank" rel="noopener">Plugin functions</a></li>
            </ul>

            <script>
            (function () {
                document.querySelectorAll('.gssr-tab-content pre').forEach(function (el) {
                    el.title = <?php echo json_encode(i18n_r('gs_Ratings/lang_Usage_Click_To_Select')); ?>;
                    el.addEventListener('click', function () {
                        var range = document.createRange();
                        range.selectNodeContents(el);
                        var sel = window.getSelection();
                        sel.removeAllRanges();
                        sel.addRange(range);
                    });
                });
            })();
            </script>

        <?php endif; ?>
        </div>
    </div>
    <?php
}
