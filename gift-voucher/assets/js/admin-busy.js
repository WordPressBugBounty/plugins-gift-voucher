/**
 * While a plugin page loads again: a veil with a spinner over the page content, and no second click.
 *
 * It starts by itself for every link and form that opens in this tab. A link that only downloads a
 * file has data-wpgv-download instead: the page stays, so a message is shown.
 * Scripts that save in the background use window.wpgvBusy.
 */
(function () {
	'use strict';

	var i18n = window.wpgvBusyTexts || {};
	var content = document.getElementById('wpbody-content');
	var frame = document.getElementById('wpbody');
	if (!content || !frame) {
		return;
	}

	var overlay = null;
	var giveUp = 0;

	function show() {
		if (overlay) {
			return;
		}
		var box = frame.getBoundingClientRect();
		var bar = document.getElementById('wpadminbar');
		overlay = document.createElement('div');
		overlay.className = 'wpgv-busy';
		overlay.style.left = box.left + 'px';
		overlay.style.width = box.width + 'px';
		overlay.style.top = Math.max(0, bar ? bar.getBoundingClientRect().bottom : 0) + 'px';
		overlay.innerHTML = '<div class="wpgv-busy__box" role="status"><span class="wpgv-busy__spinner" aria-hidden="true"></span><span class="wpgv-busy__text"></span></div>';
		overlay.querySelector('.wpgv-busy__text').textContent = i18n.working;
		frame.appendChild(overlay);
		content.setAttribute('aria-busy', 'true');
		content.inert = true; // The keyboard cannot press a button under the veil either.
		giveUp = window.setTimeout(hide, 90000); // The page load was stopped or never answered.
	}

	function hide() {
		if (!overlay) {
			return;
		}
		window.clearTimeout(giveUp);
		overlay.remove();
		overlay = null;
		content.removeAttribute('aria-busy');
		content.inert = false;
	}

	/** A message like the ones WordPress shows after a page load, under the page title. */
	function notice(text, type) {
		var before = content.querySelector('.wp-header-end') || content.querySelector('.wrap h1, .wrap h2');
		if (!before) {
			return;
		}
		var old = content.querySelector('.wpgv-js-notice');
		if (old) {
			old.remove();
		}
		var box = document.createElement('div');
		box.className = 'notice notice-' + type + ' is-dismissible wpgv-js-notice';
		box.setAttribute('role', type === 'error' ? 'alert' : 'status');
		box.appendChild(document.createElement('p')).textContent = text;
		before.parentNode.insertBefore(box, before.nextSibling);
		window.jQuery(document).trigger('wp-updates-notice-added'); // WordPress adds the close button.
		box.scrollIntoView({ block: 'center' });
	}

	window.wpgvBusy = { show: show, hide: hide, notice: notice };

	// On window, after the page's own handlers: a refused question or an invalid form has stopped the event by now.
	window.addEventListener('click', function (event) {
		var link = event.target.closest && event.target.closest('a[href]');
		if (!link || !content.contains(link) || event.defaultPrevented || event.button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
			return;
		}
		if (link.hasAttribute('data-wpgv-download')) {
			notice(link.getAttribute('data-wpgv-download'), 'info');
			return;
		}
		if ((link.target && link.target !== '_self') || link.hasAttribute('download') || !/^https?:$/.test(link.protocol)) {
			return;
		}
		if (link.hash && link.href.split('#')[0] === window.location.href.split('#')[0]) {
			return; // A place on this page.
		}
		show();
	});

	window.addEventListener('submit', function (event) {
		var form = event.target;
		var target = (event.submitter && event.submitter.getAttribute('formtarget')) || form.getAttribute('target');
		if (!event.defaultPrevented && content.contains(form) && (!target || target === '_self')) {
			show();
		}
	});

	// "Leave this page?" was answered with Stay: the timer runs once the question is closed.
	window.addEventListener('beforeunload', function (event) {
		window.setTimeout(function () {
			if (event.defaultPrevented || event.returnValue) {
				hide();
			}
		}, 300);
	});

	// The browser's Back button can bring the page back as it was left.
	window.addEventListener('pageshow', hide);
})();
