# GS Ratings

A lightweight, standalone GetSimpleCMS-CE plugin for adding star ratings
(with optional half-stars) and thumbs up/down votes to any element on a
page — no login required.

## Installation

1. Copy **both** `gs_Ratings.php` and the `gs_Ratings/` folder
   into your GetSimpleCMS `plugins/` directory, as siblings:
   ```
   plugins/
   ├── gs_Ratings.php
   └── gs_Ratings/
   ```
2. Open **Settings → Plugins** in the admin panel and activate **GS Ratings**.
3. Set a real random value for `GSSR_SALT` in `gs_Ratings.php` before
   going live (it's used to anonymize IP addresses in the database —
   don't leave the default).
4. That's it - the SQLite database is created automatically at
   `data/other/gs_Ratings.db` (GS's own data directory, same place
   your other plugins store their databases) on first use.

## Usage

### Shortcode (in page/post content)

```
{gs-star-rating id="dog-foto"}
```

With optional overrides:

```
{gs-star-rating id="dog-foto" size="l" style="2"}
```

### Template tag (in theme files)

```php
<?php gs_star_rating('cat-foto'); ?>
```

With optional overrides:

```php
<?php gs_star_rating('cat-foto', ['size' => 'l', 'style' => '2']); ?>
```

Only `id` is required — everything else falls back to the defaults set
on the **Settings** tab of the admin page.

### Available attributes

| Attribute | Values                | Default            |
|-----------|-----------------------|---------------------|
| `id`      | any unique string      | required            |
| `size`    | `s`, `m`, `l`          | Settings tab default |
| `style`   | `1`, `2`, `3`          | Settings tab default |
| `scale`   | any whole number       | Settings tab default |

The `id` is just a label — use anything unique and stable, e.g.
`dog-foto`, `homepage-hero`, `article-42`. The same `id` used in two
places (shortcode and template tag, or on two different pages) shares
the same rating pool.

## Admin panel

- **All Ratings** — every rated object at a glance: average, vote
  count, last-rated time, and a reset button per object. No need to
  visit each page individually to see how things are rated.
- **Settings** — star scale, default size/style, half-star toggle, and
  the re-rate cooldown window.
- **Usage** — quick reference for the shortcode and template tag.

## Anti-spam approach

No login is required to vote, so anonymous dedup uses a combination of:

- A salted hash of the visitor's IP address.
- A random token generated client-side and stored in `localStorage`.

A vote from the same object + token pair **overwrites** the previous
vote (re-rating is allowed) rather than adding a duplicate, but only
after the configured cooldown window has passed (default 24h). This
isn't bulletproof — nothing anonymous can be — but it discourages
casual repeat-voting without requiring accounts.

## Up/Down votes

A separate thumbs up / thumbs down widget, sharing the same size and
animation style settings as the star rating (Settings tab), and the same
anonymous anti-spam approach.

Shortcode:
```
{gs-updown id="dog-foto"}
```

Template tag:
```php
<?php gs_updown_vote('cat-foto'); ?>
```

Both accept the same optional `size`/`style` overrides as the star rating.

## Using the current page as the ID

In a theme template (not the shortcode), you can use GS's own
`get_page_slug()` tag to automatically give every page its own rating,
instead of typing an `id` by hand:

```php
<?php gs_star_rating(get_page_slug(false)); ?>
<?php gs_updown_vote(get_page_slug(false)); ?>
```

This only works in template files - the shortcode's `id="..."` is static
text parsed from the page content, so it can't call a PHP function. For
content-based use you'll still need to type the page's slug manually.
Note: the homepage's slug is `index`.

## Dynamic / JS-rendered content

For content built client-side after page load (JS-rendered galleries,
cards, lists, etc.), the shortcode can't help - it only expands text
already in the page's stored content, before your JS ever runs. Instead,
add an empty placeholder slot per item, then fetch and insert the widget
markup once your items exist in the DOM.

Placeholder slot (per item):
```html
<div class="gssr-slot" data-id="my-item-id"></div>
```

After your items are inserted into the page:
```js
GSRatings.fetchMany('rating', ['my-item-id', 'another-id']).then(function (html) {
    document.querySelectorAll('.gssr-slot').forEach(function (slot) {
        var id = slot.dataset.id;
        if (html[id]) slot.innerHTML = html[id];
    });
    GSRatings.init();
});
```

`fetchMany()` renders any number of IDs in a single request. `init()`
wires up whatever widget markup exists on the page that hasn't been
activated yet - safe to call again later if more items get added. Use
`'updown'` instead of `'rating'` for the thumbs widget.

## Reference

- [Plugin Creation](https://github.com/GetSimpleCMS-CE/GetSimpleCMS-CE/wiki/Plugin-Creation)
- [Plugin Hooks & Filters](https://github.com/GetSimpleCMS-CE/GetSimpleCMS-CE/wiki/Plugin-Hooks-&-Filters)
- [Plugin functions](https://github.com/GetSimpleCMS-CE/GetSimpleCMS-CE/wiki/Plugin-functions)

## Translations

All user-facing text (admin panel + front-end widget messages) is routed
through GS's `i18n_r()` system, keyed under the `gs_Ratings/` prefix.
To add a language, copy `gs_Ratings/lang/en_US.php` to the matching
locale file (e.g. `es_ES.php`) in the same folder and translate the
values - the keys must stay the same.

The admin panel always follows GS's own current language. The front-end
widget can optionally be pinned to a specific language from the Settings
tab (**Front-end language**), independent of the admin language - useful
if your site's audience language differs from your own. Only languages
with an actual lang file show up in that dropdown.

