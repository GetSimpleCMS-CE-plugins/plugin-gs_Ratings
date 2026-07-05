(function () {
	'use strict';

	var STAR_PATH = 'M5.3.4c.3-.6,1-.6,1.3,0l1.5,3.1,3.3.5c.6,0,.8.9.4,1.3l-2.4,2.4.6,3.4c.1.6-.5,1.1-1.1.8l-2.9-1.6-2.9,1.6c-.5.3-1.2-.2-1.1-.8l.6-3.4L.2,5.3c-.4-.4-.2-1.2.4-1.3l3.3-.5L5.3.4Z';
	var STAR_VIEWBOX = '0 0 12 12';

	function getClientToken() {
		var key = 'gssr_client_token';
		try {
			var token = window.localStorage.getItem(key);
			if (!token) {
				token = 'gssr-' + Date.now() + '-' + Math.random().toString(36).slice(2);
				window.localStorage.setItem(key, token);
			}
			return token;
		} catch (e) {
			// localStorage unavailable (private mode, etc.) - fall back to
			// a session-only token so voting still works, just without
			// cross-visit re-rate memory.
			if (!window.__gssrSessionToken) {
				window.__gssrSessionToken = 'gssr-session-' + Date.now() + '-' + Math.random().toString(36).slice(2);
			}
			return window.__gssrSessionToken;
		}
	}

	function makeStarSVG() {
		var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
		svg.setAttribute('viewBox', STAR_VIEWBOX);
		var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
		path.setAttribute('d', STAR_PATH);
		svg.appendChild(path);
		return svg;
	}

	function buildWidget(el) {
		var objectId = el.dataset.gssrId;
		var scale = parseInt(el.dataset.gssrScale, 10) || 5;
		var halfEnabled = el.dataset.gssrHalf === '1';
		var currentAvg = parseFloat(el.dataset.gssrAvg) || 0;

		var strings = {
			thanks: el.dataset.gssrMsgThanks || 'Thanks for rating!',
			genericError: el.dataset.gssrMsgError || 'Could not save your rating.',
			networkError: el.dataset.gssrMsgNetwork || 'Network error - please try again.',
			voteSingular: el.dataset.gssrVoteSingular || 'vote',
			votePlural: el.dataset.gssrVotePlural || 'votes'
		};

		var starsContainer = el.querySelector('.gssr-stars');
		var infoAvg = el.querySelector('.gssr-avg');
		var infoVotes = el.querySelector('.gssr-votes');
		var msgEl = el.querySelector('.gssr-msg');

		var stars = [];
		for (var i = 1; i <= scale; i++) {
			var starWrap = document.createElement('span');
			starWrap.className = 'gssr-star';
			starWrap.dataset.value = i;
			starWrap.appendChild(makeStarSVG());

			var halfOverlay = document.createElement('span');
			halfOverlay.className = 'gssr-star-half-fill';
			halfOverlay.style.display = 'none';
			halfOverlay.appendChild(makeStarSVG());
			starWrap.appendChild(halfOverlay);

			starsContainer.appendChild(starWrap);
			stars.push({ el: starWrap, half: halfOverlay });
		}

		function paint(value, animateIndex) {
			stars.forEach(function (star, idx) {
				var starValue = idx + 1;
				star.el.classList.remove('gssr-filled', 'gssr-just-set');
				star.half.style.display = 'none';

				if (value >= starValue) {
					star.el.classList.add('gssr-filled');
				} else if (halfEnabled && value >= starValue - 0.5) {
					star.half.style.display = 'block';
				}

				if (animateIndex !== undefined && idx === animateIndex) {
					// Force reflow so the animation class re-triggers on repeat clicks
					void star.el.offsetWidth;
					star.el.classList.add('gssr-just-set');
				}
			});
		}

		function valueFromEvent(e, starEl, starValue) {
			if (!halfEnabled) return starValue;
			var rect = starEl.getBoundingClientRect();
			var x = (e.touches ? e.touches[0].clientX : e.clientX) - rect.left;
			var isLeftHalf = x < rect.width / 2;
			return isLeftHalf ? starValue - 0.5 : starValue;
		}

		stars.forEach(function (star, idx) {
			var starValue = idx + 1;
			var starEl = star.el;

			starEl.addEventListener('mousemove', function (e) {
				paint(valueFromEvent(e, starEl, starValue));
			});

			starEl.addEventListener('mouseleave', function () {
				paint(currentAvg);
			});

			starEl.addEventListener('click', function (e) {
				var value = valueFromEvent(e, starEl, starValue);
				submitRating(objectId, value, function (result) {
					if (result.error) {
						msgEl.textContent = result.error === 'network'
							? strings.networkError
							: (result.message || strings.genericError);
						paint(currentAvg);
						return;
					}
					currentAvg = value;
					msgEl.textContent = strings.thanks;
					infoAvg.textContent = result.avg;
					infoVotes.textContent = '(' + result.votes + ' ' + (result.votes === 1 ? strings.voteSingular : strings.votePlural) + ')';
					paint(value, idx);
					setTimeout(function () { msgEl.textContent = ''; }, 3000);
				});
			});
		});

		paint(currentAvg);
	}

	function submitRating(objectId, rating, cb) {
		var params = new URLSearchParams();
		params.set('gssr_action', 'submit');
		params.set('object_id', objectId);
		params.set('rating', rating);
		params.set('client_token', getClientToken());

		// Posts back to the current page - GSSR_handle_ajax() is hooked to
		// 'index-pretemplate' and intercepts this before GS renders the
		// theme, responding with JSON and exiting early.
		fetch(window.location.href, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: params.toString()
		})
			.then(function (res) { return res.json(); })
			.then(cb)
			.catch(function () {
				cb({ error: 'network' });
			});
	}

	function buildThumbsWidget(el) {
		var objectId = el.dataset.gssrId;
		var upBtn = el.querySelector('.gssr-thumb-up');
		var downBtn = el.querySelector('.gssr-thumb-down');
		var upCount = upBtn.querySelector('.gssr-thumb-count');
		var downCount = downBtn.querySelector('.gssr-thumb-count');
		var msgEl = el.querySelector('.gssr-msg');

		var strings = {
			thanks: el.dataset.gssrMsgThanks || 'Thanks for rating!',
			genericError: el.dataset.gssrMsgError || 'Could not save your rating.',
			networkError: el.dataset.gssrMsgNetwork || 'Network error - please try again.'
		};

		function vote(direction, btn) {
			submitUpdown(objectId, direction, function (result) {
				if (result.error) {
					msgEl.textContent = result.error === 'network'
						? strings.networkError
						: (result.message || strings.genericError);
					return;
				}
				upCount.textContent = result.up;
				downCount.textContent = result.down;
				upBtn.classList.toggle('gssr-active', direction === 1);
				downBtn.classList.toggle('gssr-active', direction === -1);

				void btn.offsetWidth; // force reflow so repeat clicks re-trigger the animation
				btn.classList.remove('gssr-just-set');
				void btn.offsetWidth;
				btn.classList.add('gssr-just-set');

				msgEl.textContent = strings.thanks;
				setTimeout(function () { msgEl.textContent = ''; }, 3000);
			});
		}

		upBtn.addEventListener('click', function () { vote(1, upBtn); });
		downBtn.addEventListener('click', function () { vote(-1, downBtn); });
	}

	function submitUpdown(objectId, vote, cb) {
		var params = new URLSearchParams();
		params.set('gssr_action', 'submit_updown');
		params.set('object_id', objectId);
		params.set('vote', vote);
		params.set('client_token', getClientToken());

		fetch(window.location.href, {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: params.toString()
		})
			.then(function (res) { return res.json(); })
			.then(cb)
			.catch(function () {
				cb({ error: 'network' });
			});
	}

    function init(root) {
        root = root || document;
        root.querySelectorAll('.gssr-widget[data-gssr-id]:not([data-gssr-inited])').forEach(function (el) {
            el.setAttribute('data-gssr-inited', '1');
            buildWidget(el);
        });
        root.querySelectorAll('.gssr-thumbs-widget[data-gssr-id]:not([data-gssr-inited])').forEach(function (el) {
            el.setAttribute('data-gssr-inited', '1');
            buildThumbsWidget(el);
        });
    }

    /**
     * Fetches rendered widget HTML for a batch of object IDs - for use
     * with content built client-side (JS-rendered galleries/cards, etc.)
     * where there's no server-rendered page content for the shortcode to
     * ever run against. Returns a promise resolving to { id: htmlString }.
     *
     * Usage:
     *   GSRatings.fetchMany('rating', ['repo-a', 'repo-b']).then(function (html) {
     *       document.getElementById('repo-a-rating').innerHTML = html['repo-a'];
     *       document.getElementById('repo-b-rating').innerHTML = html['repo-b'];
     *       GSRatings.init(); // wire up whatever was just inserted
     *   });
     */
    function fetchMany(type, ids) {
        var params = new URLSearchParams();
        params.set('gssr_action', 'render_widgets');
        params.set('type', type === 'updown' ? 'updown' : 'rating');
        params.set('ids', Array.isArray(ids) ? ids.join(',') : ids);

        return fetch(window.location.href, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: params.toString()
        })
            .then(function (res) { return res.json(); })
            .then(function (result) { return (result && result.ok) ? result.html : {}; })
            .catch(function () { return {}; });
    }

    // Public API for content inserted after initial page load (JS-built
    // galleries, cards, etc.) - see fetchMany() above for the full pattern.
    window.GSRatings = {
        init: init,
        fetchMany: fetchMany
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { init(); });
    } else {
        init();
    }
})();
