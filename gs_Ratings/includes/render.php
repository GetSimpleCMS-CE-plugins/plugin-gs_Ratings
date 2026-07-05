<?php
/**
 * GS Star Rating - Widget rendering
 *
 * Single source of truth used by BOTH the {gs-star-rating} shortcode
 * and the gs_star_rating() template function, so their output can
 * never drift out of sync.
 */

if (!defined('IN_GS')) die('Direct access not allowed.');

function GSSR_render_rating($object_id, $args = array()) {
	if (empty($object_id)) return '';

	$args = GSSR_parse_args($args, 'star');
	$settings = GSSR_get_settings();
	$db = GSSR_get_db();

	// Current aggregate, rendered server-side so the widget shows a
	// sensible value even before JS finishes attaching.
	$stmt = $db->prepare("SELECT AVG(rating) as avg, COUNT(*) as votes FROM ratings WHERE object_id = ?");
	$stmt->execute(array($object_id));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);
	$avg = $row && $row['votes'] > 0 ? round($row['avg'], 2) : 0;
	$votes = $row ? (int)$row['votes'] : 0;

	$objIdAttr   = GSSR_esc($object_id);
	$scaleAttr   = (int)$args['scale'];
	$sizeClass   = 'gssr-size-' . GSSR_esc($args['size']);
	$styleClass  = 'gssr-style-' . GSSR_esc($args['style']);
	$iconClass   = 'gssr-icon-' . GSSR_esc($args['icon']);
	$halfAttr	= $settings['half_stars'] ? '1' : '0';
	$voteLabel   = $votes === 1 ? i18n_r('gs_Ratings/lang_Vote_Singular') : i18n_r('gs_Ratings/lang_Vote_Plural');

	ob_start();
	?>
<?php echo GSSR_gradient_defs(); ?>
<div class="gssr-widget <?php echo $sizeClass; ?> <?php echo $styleClass; ?> <?php echo $iconClass; ?>"
	 data-gssr-id="<?php echo $objIdAttr; ?>"
	 data-gssr-scale="<?php echo $scaleAttr; ?>"
	 data-gssr-half="<?php echo $halfAttr; ?>"
	 data-gssr-avg="<?php echo GSSR_esc($avg); ?>"
	 data-gssr-votes="<?php echo (int)$votes; ?>"
	 data-gssr-msg-thanks="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Thanks')); ?>"
	 data-gssr-msg-error="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Generic_Error')); ?>"
	 data-gssr-msg-network="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Network_Error')); ?>"
	 data-gssr-vote-singular="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Vote_Singular')); ?>"
	 data-gssr-vote-plural="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Vote_Plural')); ?>">
	<div class="gssr-stars" role="radiogroup" aria-label="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Rate_This')); ?>"></div>
	<div class="gssr-info">
		<span class="gssr-avg"><?php echo GSSR_esc($avg); ?></span>/<span class="gssr-scale"><?php echo $scaleAttr; ?></span>
		<span class="gssr-votes">(<?php echo (int)$votes; ?> <?php echo GSSR_esc($voteLabel); ?>)</span>
		<span class="gssr-msg" aria-live="polite"></span>
	</div>
</div>
	<?php
	return trim(ob_get_clean());
}

/**
 * Shared SVG gradient definitions used by the "gradient" icon style for
 * both widgets. Safe to include once per widget instance even if that
 * means duplicate IDs across multiple instances on the same page -
 * they're static/identical everywhere, so browsers resolving url(#id)
 * to the first match in the document still render correctly.
 */
function GSSR_gradient_defs() {
	return '<svg width="0" height="0" style="position:absolute" aria-hidden="true" focusable="false">
<defs>
<linearGradient id="gssr-grad-star" x1="0%" y1="0%" x2="100%" y2="100%">
<stop offset="0%" stop-color="#ff6f47"/>
<stop offset="100%" stop-color="#ffcd0f"/>
</linearGradient>
<linearGradient id="gssr-grad-thumb-up" x1="0%" y1="0%" x2="100%" y2="0%">
<stop offset="0%" stop-color="#f60"/>
<stop offset="100%" stop-color="#ffc266"/>
</linearGradient>
<linearGradient id="gssr-grad-thumb-down" x1="100%" y1="0%" x2="0%" y2="0%">
<stop offset="0%" stop-color="#f60"/>
<stop offset="100%" stop-color="#ffc266"/>
</linearGradient>
</defs>
</svg>';
}

/**
 * Template function for direct use in theme files:
 *   <?php gs_star_rating('cat-foto'); ?>
 *   <?php gs_star_rating('cat-foto', ['size' => 'l', 'style' => '2']); ?>
 */
function gs_star_rating($object_id, $args = array()) {
	echo GSSR_render_rating($object_id, $args);
}

/**
 * Up/down vote widget. Shares the same size/style settings and defaults
 * as the star rating widget (via GSSR_parse_args) so there's one set of
 * visual options to configure rather than a second parallel set.
 */
function GSSR_render_updown($object_id, $args = array()) {
	if (empty($object_id)) return '';

	$args = GSSR_parse_args($args, 'thumb');
	$db = GSSR_get_db();

	$stmt = $db->prepare("SELECT SUM(vote = 1) as up, SUM(vote = -1) as down FROM updown_votes WHERE object_id = ?");
	$stmt->execute(array($object_id));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);
	$up = $row ? (int)$row['up'] : 0;
	$down = $row ? (int)$row['down'] : 0;

	$objIdAttr  = GSSR_esc($object_id);
	$sizeClass  = 'gssr-size-' . GSSR_esc($args['size']);
	$styleClass = 'gssr-style-' . GSSR_esc($args['style']);
	$iconClass  = 'gssr-icon-' . GSSR_esc($args['icon']);

	ob_start();
	?>
<?php echo GSSR_gradient_defs(); ?>
<div class="gssr-thumbs-widget <?php echo $sizeClass; ?> <?php echo $styleClass; ?> <?php echo $iconClass; ?>"
	 data-gssr-id="<?php echo $objIdAttr; ?>"
	 data-gssr-up="<?php echo $up; ?>"
	 data-gssr-down="<?php echo $down; ?>"
	 data-gssr-msg-thanks="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Thanks')); ?>"
	 data-gssr-msg-error="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Generic_Error')); ?>"
	 data-gssr-msg-network="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Network_Error')); ?>">
	<button type="button" class="gssr-thumb gssr-thumb-up" aria-label="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Thumb_Up')); ?>">
		<svg viewBox="0 0 12 12"><path d="M.6,4.9h1.6v6.5H.6c-.3,0-.5-.2-.5-.5v-5.4c0-.3.2-.5.5-.5M3.4,4.2L6.9.7c0,0,.2-.1.4,0l.5.3c.3.2.4.5.3.9l-.6,2.5h3.5c.6,0,1.1.5,1.1,1.1v1.1c0,.1,0,.3,0,.4l-1.7,4.1c0,.2-.3.3-.5.3H3.8c-.3,0-.5-.2-.5-.5v-6.3c0-.1,0-.3.2-.4"/></svg>
		<span class="gssr-thumb-count"><?php echo $up; ?></span>
	</button>
	<button type="button" class="gssr-thumb gssr-thumb-down" aria-label="<?php echo GSSR_esc(i18n_r('gs_Ratings/lang_Thumb_Down')); ?>">
		<svg viewBox="0 0 12 12"><path d="M11.4,7.1h-1.6V.6h1.6c.3,0,.5.2.5.5v5.4c0,.3-.2.5-.5.5M8.6,7.8l-3.5,3.5c0,0-.2.1-.4,0l-.5-.3c-.3-.2-.4-.5-.3-.9l.6-2.5H1.1C.5,7.7,0,7.2,0,6.6v-1.1c0-.1,0-.3,0-.4L1.8,1c0-.2.3-.3.5-.3h5.9c.3,0,.5.2.5.5v6.3c0,.1,0,.3-.2.4"/></svg>
		<span class="gssr-thumb-count"><?php echo $down; ?></span>
	</button>
	<span class="gssr-msg" aria-live="polite"></span>
</div>
	<?php
	return trim(ob_get_clean());
}

/**
 * Template function for direct use in theme files:
 *   <?php gs_updown_vote('cat-foto'); ?>
 *   <?php gs_updown_vote('cat-foto', ['size' => 'l', 'style' => '2']); ?>
 */
function gs_updown_vote($object_id, $args = array()) {
	echo GSSR_render_updown($object_id, $args);
}

/**
 * Shortcode handler for use in page/post content:
 *   {gs-star-rating id="dog-foto"}
 *   {gs-star-rating id="dog-foto" size="l" style="2"}
 *   {gs-updown id="dog-foto"}
 *   {gs-updown id="dog-foto" size="l" style="2"}
 *
 * Hooked into GS's content output filter in gs_Ratings.php.
 */
function GSSR_shortcode_filter($content) {
	if (strpos($content, 'gs-star-rating') !== false) {
		$content = preg_replace_callback(
			'/\{gs-star-rating\s+([^}]*)\}/i',
			function ($matches) {
				$attrString = $matches[1];
				if (!preg_match('/id\s*=\s*"([^"]+)"/', $attrString, $idMatch)) {
					return ''; // no id given, nothing sensible to render
				}
				return GSSR_render_rating($idMatch[1], $attrString);
			},
			$content
		);
	}

	if (strpos($content, 'gs-updown') !== false) {
		$content = preg_replace_callback(
			'/\{gs-updown\s+([^}]*)\}/i',
			function ($matches) {
				$attrString = $matches[1];
				if (!preg_match('/id\s*=\s*"([^"]+)"/', $attrString, $idMatch)) {
					return '';
				}
				return GSSR_render_updown($idMatch[1], $attrString);
			},
			$content
		);
	}

	return $content;
}
