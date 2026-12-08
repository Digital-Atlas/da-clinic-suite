/* Digital Atlas Clinic Suite — CTA tracking. Tags CTA links so one Freshpaint CSS selector works on every site.
   Freshpaint records only an element's class, id and href, so the class (dacs-cta-book-appointment) is what its
   event matches; the data attributes are for GTM and debugging. Sends nothing itself. No jQuery. */
(function () {
	'use strict';

	var cfg = window.dacsCta || {};
	var SELF = location.hostname.replace(/^www\./, '');
	var rules = (cfg.rules || []).map(function (r) {
		return {
			cta: r.cta,
			urls: (r.urls || []).map(parse).filter(Boolean),
			selectors: (r.selectors || []).filter(Boolean).join(',')
		};
	});
	if (!rules.length) return;

	// Most specific first: the UiCore mobile drawer also carries .uicore-navbar.
	var PLACES = [
		['top_bar', '.uicore-top-bar'],
		['mobile_menu', '.uicore-navigation-wrapper, .uicore-mobile-menu-wrapper'],
		['header', 'header, #wrapper-navbar, .uicore-navbar, [data-elementor-type="header"]'],
		['footer', 'footer, [data-elementor-type="footer"]']
	];

	function parse(u) {
		try {
			var x = new URL(u, location.href);
			return { host: x.hostname.replace(/^www\./, ''), path: x.pathname.replace(/\/+$/, '').toLowerCase() };
		} catch (e) { return null; }
	}

	function placement(a) {
		for (var i = 0; i < PLACES.length; i++) {
			if (a.closest(PLACES[i][1])) return PLACES[i][0];
		}
		return 'content';
	}

	function ctaFor(a) {
		var link = a.getAttribute('href') ? parse(a.href) : null;
		for (var i = 0; i < rules.length; i++) {
			var r = rules[i];
			if (r.selectors) {
				try { if (a.matches(r.selectors)) return r.cta; } catch (e) { /* bad selector from a filter */ }
			}
			if (!link) continue;
			for (var j = 0; j < r.urls.length; j++) {
				var u = r.urls[j];
				if (u.host !== link.host) continue;
				// A bare domain only counts for another site (e.g. a booking vendor), never this one,
				// so a Booking Page URL set to the homepage can't tag every internal link.
				if (u.path === '') { if (u.host !== SELF) return r.cta; continue; }
				if (link.path === u.path || link.path.indexOf(u.path + '/') === 0) return r.cta;
			}
		}
		return '';
	}

	function tag(a) {
		if (!a || a.nodeType !== 1 || a.hasAttribute('data-dacs-cta')) return;
		var cta = ctaFor(a);
		if (!cta) return;
		var where = placement(a);
		a.setAttribute('data-dacs-cta', cta);
		a.setAttribute('data-dacs-placement', where);
		a.classList.add('dacs-cta-' + cta.replace(/_/g, '-'), 'dacs-cta-at-' + where.replace(/_/g, '-'));
	}

	function scan(root) {
		if (root.matches && root.matches('a[href]')) tag(root);
		if (root.querySelectorAll) Array.prototype.forEach.call(root.querySelectorAll('a[href]'), tag);
	}

	scan(document);

	// Menus and popups added after load (sticky headers, mobile drawers).
	if ('MutationObserver' in window) {
		new MutationObserver(function (muts) {
			muts.forEach(function (m) { Array.prototype.forEach.call(m.addedNodes, scan); });
		}).observe(document.documentElement, { childList: true, subtree: true });
	}

	// Safety net: tag on the way down, before Freshpaint's own click handler reads the element.
	window.addEventListener('click', function (e) {
		var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
		if (a) tag(a);
	}, true);
})();
