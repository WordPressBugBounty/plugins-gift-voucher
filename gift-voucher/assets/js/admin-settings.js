/**
 * The Settings screen: a menu on the left, one section at a time, panels, switches and a save bar.
 *
 * Everything here rearranges what voucher_settings.php prints. The page is one form whose handler
 * writes every field in one pass, so rows are only moved inside that form and no field is renamed,
 * disabled or removed. The map is wpgv_settings_layout() in include/settings-layout.php.
 *
 * wpgvSettingsBuild() is called inline right after the form, not on DOM ready: TinyMCE starts in
 * the footer, and an editor that is moved after it started loses its content. If this script does
 * not run, the original tabs are still there and work.
 */
(function ($) {
	'use strict';

	var layout = window.wpgvSettingsLayout || {};
	var i18n = layout.i18n || {};
	var OPEN_KEY = 'wpgvSettingsSection';
	var $form;
	var $bar;
	var dirty = false;
	var submitting = false;

	function field(name) {
		return $form.find(':input').filter(function () { return this.name === name; }).first();
	}

	function rowOf(name) {
		return field(name).closest('tr');
	}

	function sectionEl(slug) {
		return $form.children('.wpgv-set-section').filter(function () {
			return this.getAttribute('data-section') === slug;
		});
	}

	// ---- Sections and panels --------------------------------------------------------------

	function addPanel($section, title) {
		var $panel = $('<div class="wpgv-set-panel"></div>');
		if (title) {
			$('<h3 class="wpgv-set-panel__title"></h3>').text(title).appendTo($panel);
		}
		var $table = $('<table class="form-table" role="presentation"><tbody></tbody></table>').appendTo($panel);
		$panel.appendTo($section);
		return $table.children('tbody');
	}

	function buildSections() {
		var $tables = $form.children('table.tab-content');
		var $anchor = $tables.first();

		$.each(layout.sections, function (slug, section) {
			var $section = $('<div class="wpgv-set-section"></div>').attr('data-section', slug);
			$('<h2 class="wpgv-set-section__title"></h2>').text(section.title).appendTo($section);
			$('<p class="wpgv-set-section__description"></p>').text(section.description).appendTo($section);
			$section.insertBefore($anchor);
			$.each(section.panels, function (i, panel) {
				var $body = addPanel($section, panel.title);
				$.each(panel.fields, function (j, name) {
					$body.append(rowOf(name));
				});
				if (!$body.children().length) {
					$body.closest('.wpgv-set-panel').remove();
				}
			});
		});

		// A field the map does not list goes to the section named like its old tab, never away.
		$tables.each(function () {
			var $rows = $(this).find('> tbody > tr').filter(function () { return $(this).find(':input').length > 0; });
			if ($rows.length) {
				var $section = sectionEl(this.id);
				addPanel($section.length ? $section : sectionEl('general'), i18n.other).append($rows);
			}
		});
	}

	// ---- Switches ---------------------------------------------------------------------------

	function isOn(name) {
		return String(field(name).val()) === layout.switches[name][0];
	}

	function buildSwitch(name) {
		var $select = field(name);
		if (!$select.is('select')) {
			return;
		}
		var id = 'wpgv-switch-' + name;
		var $switch = $('<button type="button" class="wpgv-set-switch" role="switch"><span class="wpgv-set-switch__track" aria-hidden="true"></span><span class="wpgv-set-switch__text"></span></button>').attr('id', id);

		function sync() {
			$switch.attr('aria-checked', isOn(name) ? 'true' : 'false');
			$switch.find('.wpgv-set-switch__text').text(isOn(name) ? i18n.on : i18n.off);
		}

		// The label names the switch, not its On/Off text, and a click on it still works.
		var $label = $select.closest('tr').children('th').find('label').first();
		$label.attr({ 'for': id, id: id + '-label' });
		$switch.attr('aria-labelledby', id + '-label');

		$switch.on('click', function () {
			$select.val(layout.switches[name][isOn(name) ? 1 : 0]).trigger('change');
			markDirty();
		});
		$select.on('change', sync).addClass('wpgv-set-native').after($switch);
		sync();
	}

	function showWhileOn(name, $rows) {
		function sync() {
			$rows.toggleClass('wpgv-set-off', !isOn(name));
		}
		field(name).on('change', sync);
		sync();
	}

	function buildDependents() {
		$.each(layout.sections, function (slug, section) {
			$.each(section.panels, function (i, panel) {
				if (panel.master && field(panel.master).length) {
					var $row = rowOf(panel.master);
					showWhileOn(panel.master, $row.siblings('tr'));
				}
			});
		});
		$.each(layout.dependents, function (name, rows) {
			var $rows = $();
			$.each(rows, function (i, dependent) { $rows = $rows.add(rowOf(dependent)); });
			showWhileOn(name, $rows);
		});
	}

	// ---- Voucher styles and colors -----------------------------------------------------------

	// The multiple select stays in the form; each of its options gets a button.
	function buildStyles() {
		var $select = field('voucher_style[]');
		var $group = $('<div class="wpgv-set-choices" role="group"></div>').attr('aria-label', $select.closest('tr').find('label').text().trim());
		$select.children('option').each(function () {
			var option = this;
			$('<button type="button" class="wpgv-set-choice"></button>')
				.text($(option).text().trim())
				.attr('aria-pressed', option.selected ? 'true' : 'false')
				.on('click', function () {
					option.selected = !option.selected;
					this.setAttribute('aria-pressed', option.selected ? 'true' : 'false');
					markDirty();
				})
				.appendTo($group);
		});
		$select.addClass('wpgv-set-native').before($group);
	}

	// WCAG relative luminance of #rgb or #rrggbb; null for anything else.
	function luminance(color) {
		var hex = String(color).replace('#', '');
		if (/^[0-9a-f]{3}$/i.test(hex)) {
			hex = hex.replace(/./g, '$&$&');
		}
		if (!/^[0-9a-f]{6}$/i.test(hex)) {
			return null;
		}
		var parts = [0, 2, 4].map(function (at) {
			var value = parseInt(hex.substr(at, 2), 16) / 255;
			return value <= 0.03928 ? value / 12.92 : Math.pow((value + 0.055) / 1.055, 2.4);
		});
		return 0.2126 * parts[0] + 0.7152 * parts[1] + 0.0722 * parts[2];
	}

	function buildContrast() {
		var colors = { voucher_bgcolor: field('voucher_bgcolor').val(), voucher_color: field('voucher_color').val() };
		var $note = $('<p class="wpgv-set-contrast" role="status"></p>').appendTo(field('voucher_color').closest('td'));

		function sync() {
			var a = luminance(colors.voucher_bgcolor);
			var b = luminance(colors.voucher_color);
			if (a === null || b === null) {
				$note.text('');
				return;
			}
			var ratio = (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
			var shown = (Math.floor(ratio * 10) / 10).toFixed(1);
			$note.toggleClass('is-low', ratio < 4.5).text((ratio < 4.5 ? i18n.unreadable : i18n.readable).replace('%s', shown));
		}

		// admin-script.js sends the picked color; the field itself is only updated after that.
		$form.on('wpgvcolor', function (event, color) {
			colors[event.target.name] = color;
			sync();
		});
		sync();
	}

	// ---- Menu -------------------------------------------------------------------------------

	function buildNav() {
		var $nav = $('<nav class="wpgv-set-nav"></nav>').attr('aria-label', i18n.navLabel);
		$.each(layout.groups, function (i, group) {
			var $group = $('<div class="wpgv-set-nav__group"></div>').appendTo($nav);
			$('<p class="wpgv-set-nav__label"></p>').text(group.title).appendTo($group);
			$.each(group.sections, function (j, slug) {
				$('<a class="wpgv-set-nav__link"></a>')
					.attr({ href: '#' + slug, 'data-section': slug })
					.text(layout.sections[slug].title)
					.appendTo($group);
			});
		});
		$nav.on('click', '.wpgv-set-nav__link', function (event) {
			event.preventDefault();
			var slug = this.getAttribute('data-section');
			open(slug);
			window.history.replaceState(null, '', '#' + slug);
			scrollToSection();
		});
		return $nav;
	}

	function open(slug) {
		if (!Object.prototype.hasOwnProperty.call(layout.sections, slug)) {
			return false;
		}
		$form.children('.wpgv-set-section').removeClass('is-open');
		sectionEl(slug).addClass('is-open');
		$('.wpgv-set-nav__link').each(function () {
			if (this.getAttribute('data-section') === slug) {
				this.setAttribute('aria-current', 'page');
				// On a phone the menu is one row that scrolls sideways: bring the link into view.
				var nav = $(this).closest('.wpgv-set-nav')[0];
				nav.scrollLeft = this.offsetLeft - (nav.clientWidth - this.offsetWidth) / 2;
			} else {
				this.removeAttribute('aria-current');
			}
		});
		try { window.sessionStorage.setItem(OPEN_KEY, slug); } catch (e) { /* storage blocked */ }
		return true;
	}

	function scrollToSection() {
		var top = $form[0].getBoundingClientRect().top - 100;
		if (top < 0) {
			window.scrollBy(0, top);
		}
	}

	// ---- Save bar ---------------------------------------------------------------------------

	function markDirty() {
		dirty = true;
		syncBar();
	}

	function syncBar() {
		$bar.toggleClass('is-dirty', dirty);
		$bar.find('.wpgv-set-bar__state').text(dirty ? i18n.unsaved : i18n.clean);
	}

	function buildBar() {
		var $submit = $form.find('input[name="submit"]');
		$submit.closest('.submit').addClass('wpgv-set-submit');
		$bar = $('<div class="wpgv-set-bar"><span class="wpgv-set-bar__state" aria-live="polite"></span><button type="button" class="button button-primary button-large wpgv-set-bar__save"></button></div>');
		$bar.find('button').text(i18n.save).on('click', function () {
			$submit[0].click(); // The handler looks for this button's name in the request.
		});
		$form.append($bar);
		syncBar();
	}

	function watchChanges() {
		$form.on('input change', ':input', function (event) {
			if (event.originalEvent && event.originalEvent.isTrusted) {
				markDirty();
			}
		});
		$form.on('click', '#wpgv-add-quote, .wpgv-remove-quote', markDirty);
		$form.on('wpgvcolor', markDirty);
		$(document).on('tinymce-editor-init', function (event, editor) {
			if ($.contains($form[0], editor.getElement())) {
				editor.on('input change undo redo', markDirty);
			}
		});
		$form.on('submit', function () {
			submitting = true;
			$bar.find('button').prop('disabled', true).text(i18n.saving);
		});
		$(window).on('beforeunload', function (event) {
			if (dirty && !submitting) {
				event.preventDefault();
				event.originalEvent.returnValue = '';
				return '';
			}
		});
		// Coming back with the browser's Back button restores the page as it was left.
		$(window).on('pageshow', function (event) {
			if (event.originalEvent.persisted) {
				submitting = false;
				$bar.find('button').prop('disabled', false).text(i18n.save);
			}
		});
	}

	// The browser refuses to save while a field is invalid, but cannot show one in a closed
	// section: open the section of the first such field. "invalid" does not bubble, so capture.
	function revealInvalid() {
		var handled = false;
		$form[0].addEventListener('invalid', function (event) {
			if (handled) {
				return;
			}
			handled = true;
			window.setTimeout(function () { handled = false; }, 0);
			$(event.target).closest('tr').removeClass('wpgv-set-off');
			open($(event.target).closest('.wpgv-set-section').attr('data-section'));
		}, true);
	}

	// ---- Build ------------------------------------------------------------------------------

	window.wpgvSettingsBuild = function () {
		$form = $('#voucher-settings');
		if (!$form.length || !layout.sections) {
			return;
		}
		buildSections();
		Object.keys(layout.switches).forEach(buildSwitch);
		buildDependents();
		buildStyles();
		buildContrast();
		buildBar();

		$form.closest('.wpgiftv-col75').before($('<div class="wpgv-set-aside"></div>').append(buildNav()));

		// The setup button joins the page title; notices go below both.
		var $title = $('.wpgiftv-settings > h1');
		$form.siblings('a.button').removeClass('button-large button-primary alignright').addClass('wpgv-set-setup').insertAfter($title);
		$title.siblings('hr').first().addClass('wp-header-end');

		watchChanges();
		revealInvalid();
		$(window).on('hashchange', function () { open(window.location.hash.slice(1)); });

		var stored = '';
		try { stored = window.sessionStorage.getItem(OPEN_KEY); } catch (e) { /* storage blocked */ }
		if (!open(window.location.hash.slice(1)) && !open(stored)) {
			open('general');
		}
		document.documentElement.classList.add('wpgv-set-ux');
	};
})(jQuery);
