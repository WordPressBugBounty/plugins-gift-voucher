/**
 * The Add Order page, as Manual Order in Gift Cards Pro: cards to pick from, with search and
 * filters, checks under the fields and a live summary.
 *
 * The form is printed by include/manual-order-page.php and is posted as it is; it also works
 * without this script. The cards only set the "source" select, which is what the server reads.
 * The recipient fields and the value of a priced card are handled in admin-script.js.
 */
(function ($) {
	'use strict';

	var i18n = window.wpgvAddOrder || {};
	var $form = $('#wpgv-manual-order');
	if (!$form.length) {
		return;
	}
	var $source = $('#wpgv_manual_source');
	var $picker = $form.find('.wpgv-mo__picker');
	var $cards = $picker.find('.wpgv-mo__cards');
	var $cardList = $cards.find('.wpgv-mo__card');
	var $summary = $form.find('[data-wpgv-summary]');

	var settingsExpiry = String($summary.find('[data-wpgv-sum="expiry"]').data('empty') || '');

	/** Whether the chosen card is a Designer card. */
	function isDesigned() {
		return String($source.val()).indexOf('cards:') === 0;
	}

	// Same rules as wpgv_price_format().
	function money(value) {
		var amount = String(value);
		if (amount === '' || isNaN(amount)) {
			return '–';
		}
		var format = $form.data('number-format');
		if (format === 'comma' || format === 'dot') {
			var parts = Number(amount).toFixed(2).split('.');
			parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, format === 'dot' ? '.' : ',');
			amount = parts.join(format === 'dot' ? ',' : '.');
		}
		var currency = $form.data('currency');
		return $form.data('currency-side') === 'left' ? currency + ' ' + amount : amount + ' ' + currency;
	}

	// ---- Search and filters (shops with more than 8 cards) --------------------------------

	var $filters = $picker.find('.wpgv-mo__filters');
	var $orientations = $filters.find('[data-wpgv-orientation]');
	// Landscape cards show first when the shop has both.
	var defaultOrientation = $orientations.length ? 'landscape' : '';
	var orientation = defaultOrientation;

	function filterCards() {
		if (!$filters.length) {
			return;
		}
		var query = $filters.find('[data-wpgv-filter="search"]').val().trim().toLowerCase().replace(/^#/, '');
		var category = $filters.find('[data-wpgv-filter="category"]').val() || '';
		var shown = 0;
		var elsewhere = 0;
		$cardList.each(function () {
			var input = $(this).find('input')[0];
			var match = (!query || input.getAttribute('data-title').toLowerCase().indexOf(query) !== -1 || input.value.split(':')[1].indexOf(query) !== -1)
				&& (!category || this.getAttribute('data-categories').split(',').indexOf(category) !== -1);
			var visible = match && (!orientation || this.getAttribute('data-orientation') === orientation);
			this.hidden = !visible;
			if (visible) {
				shown++;
			} else if (match) {
				elsewhere++;
			}
		});
		$orientations.each(function () {
			$(this).attr('aria-pressed', $(this).attr('data-wpgv-orientation') === orientation ? 'true' : 'false');
		});
		$cards.prop('hidden', !shown).scrollTop(0);
		$picker.find('.wpgv-mo__no-cards').prop('hidden', !!shown);
		$picker.find('[data-wpgv-other-orientation]').prop('hidden', !elsewhere)
			.text((orientation === 'landscape' ? i18n.showPortrait : i18n.showLandscape).replace('%s', elsewhere));
		$filters.find('[data-wpgv-card-count]').text(shown === $cardList.length
			? i18n.cards.replace('%s', shown)
			: i18n.cardsOf.replace('%1$s', shown).replace('%2$s', $cardList.length));
	}

	function resetFilters() {
		$filters.find('[data-wpgv-filter]').val('');
		orientation = defaultOrientation;
		filterCards();
	}

	$filters.on('input change', '[data-wpgv-filter]', filterCards);
	$filters.on('keydown', '[data-wpgv-filter="search"]', function (event) {
		if (event.key === 'Enter') {
			event.preventDefault(); // Would send the order.
		}
	});
	$orientations.on('click', function () {
		orientation = $(this).attr('data-wpgv-orientation');
		filterCards();
	});
	$picker.on('click', '[data-wpgv-other-orientation]', function () {
		orientation = orientation === 'landscape' ? 'portrait' : 'landscape';
		filterCards();
		$orientations.filter('[aria-pressed="true"]').trigger('focus');
	});
	$picker.on('click', '[data-wpgv-clear-filters]', function () {
		resetFilters();
		$filters.find('[data-wpgv-filter="search"]').trigger('focus');
	});

	// ---- Cards ----------------------------------------------------------------------------

	// Scrolls the list to the chosen card, or the first one, and returns its radio.
	function reachCard() {
		var $card = $cardList.filter('.is-selected');
		if ($card.length ? $card[0].hidden : !$cardList.not('[hidden]').length) {
			resetFilters();
		}
		if ($card.length && $card[0].hidden) {
			orientation = $card.attr('data-orientation');
			filterCards();
		}
		$card = $card.length ? $card : $cardList.not('[hidden]').first();
		var list = $cards[0];
		list.scrollTop += $card[0].getBoundingClientRect().top - list.getBoundingClientRect().top - (list.clientHeight - $card[0].offsetHeight) / 2;
		return $card.find('input')[0];
	}

	function goToCards() {
		var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
		$('#wpgv-mo-card-title').closest('section')[0].scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
		reachCard().focus({ preventScroll: true });
	}

	$cards.on('change', 'input', function () {
		$source.val(this.value).trigger('change');
	});
	$cards.find('[data-wpgv-card-price]').each(function () {
		$(this).text(money($(this).attr('data-wpgv-card-price')));
	});
	$form.on('click', '[data-wpgv-goto-card]', goToCards);

	// ---- Summary --------------------------------------------------------------------------

	function put(name, value) {
		var $line = $summary.find('[data-wpgv-sum="' + name + '"]');
		$line.text(value || $line.data('empty') || '').prop('hidden', $line.is('.wpgv-mo__summary-line') && !value);
	}

	function sync() {
		var chosen = $source.val();
		var $card = $();
		$cardList.each(function () {
			var input = $(this).find('input')[0];
			input.checked = input.value === chosen;
			$(this).toggleClass('is-selected', input.checked);
			if (input.checked) {
				$card = $(input);
			}
		});
		$form.find('.wpgv-mo__segmented input').each(function () {
			$(this).parent().toggleClass('is-checked', this.checked);
		});
		$form.find('[data-wpgv-count]').text($('#wpgv_manual_message').val().length);

		$summary.find('.wpgv-mo__summary-card').toggleClass('is-empty', !$card.length);
		$summary.find('.wpgv-mo__summary-empty').prop('hidden', !!$card.length);
		$summary.find('.wpgv-mo__summary-info, .wpgv-mo__summary-preview img').prop('hidden', !$card.length);
		if ($card.length) {
			var image = $card.data('images')[$('#wpgv_manual_style').val()];
			var price = $card.data('price');
			$summary.find('img').attr('src', image);
			$summary.find('.wpgv-mo__backdrop').css('background-image', 'url("' + image + '")');
			put('title', $card.data('title'));
			$summary.find('[data-wpgv-preview]').prop('hidden', !isDesigned());
			put('kind', $card.data('kind'));
			put('price', price === '' ? '' : i18n.fixedPrice.replace('%s', money(price)));
			$cards.removeClass('is-invalid');
			$picker.find('[data-wpgv-card-error]').prop('hidden', true);
		}

		// The browser draws a designed card itself, so PDF styles are not for it. It may have its own expiry.
		$('#wpgv_manual_style').closest('.wpgv-mo__field').prop('hidden', isDesigned());
		var defaultExpiry = $card.length && $card.data('expiry') ? String($card.data('expiry')) : settingsExpiry;
		$('[data-wpgv-default-expiry]').text(defaultExpiry);
		$summary.find('[data-wpgv-sum="expiry"]').data('empty', defaultExpiry);

		var buyer = $('#wpgv_manual_buyer_name').val().trim();
		var recipient = $form.find('input[name="buying_for"]:checked').val() === 'yourself' ? '' : $('#wpgv_manual_recipient_name').val().trim();
		var expiry = $('#wpgv_manual_expiry').val();
		put('people', buyer && recipient ? buyer + ' → ' + recipient : buyer);
		put('code', $('#wpgv_manual_code').val());
		put('expiry', expiry ? new Date(expiry + 'T00:00').toLocaleDateString() : '');
		put('total', money($('#wpgv_manual_amount').val()));
	}

	// ---- Designed cards: drawn here, code included, and posted with the form ----------------

	/** Draws the chosen card with the typed texts; calls ready(picture, code) or failed(text). */
	function drawCard(ready, failed) {
		var fields = $form.serializeArray().filter(function (field) {
			return ['action', 'card_code', 'card_picture'].indexOf(field.name) === -1;
		});
		$.post(ajaxurl, fields.concat({ name: 'action', value: 'wpgv_draw_manual_order' })).done(function (response) {
			if (!response || !response.success) {
				failed(response && response.data && response.data.message ? response.data.message : i18n.drawFailed);
				return;
			}
			window.wpgv_draw_card(response.data, function (picture) {
				ready(picture, response.data.couponcode);
			}, function () {
				failed(i18n.drawFailed);
			});
		}).fail(function () {
			failed(i18n.drawFailed);
		});
	}

	$summary.on('click', '[data-wpgv-preview]', function () {
		var $button = $(this);
		window.wpgvBusy.show();
		drawCard(function (picture) {
			window.wpgvBusy.hide();
			window.wpgvZoom.open($button, picture, i18n.preview);
		}, function (text) {
			window.wpgvBusy.hide();
			window.wpgvBusy.notice(text, 'error');
		});
	});

	// ---- Checks: the browser's own, shown under the field ---------------------------------

	function check(input) {
		var $input = $(input);
		var $field = $input.closest('.wpgv-mo__field');
		var message = $field.is(':visible') ? input.validationMessage : '';
		var $error = $field.find('.wpgv-mo__error');
		if (message && !$error.length) {
			$error = $('<p class="wpgv-mo__error"></p>').attr('id', input.id + '-error').appendTo($field);
		}
		$error.text(message).prop('hidden', !message);
		$input.toggleClass('is-invalid', !!message);
		if (message) {
			$input.attr({ 'aria-invalid': 'true', 'aria-describedby': input.id + '-error' });
		} else {
			$input.removeAttr('aria-invalid aria-describedby');
		}
		return !message;
	}

	var $fields = $form.find('.wpgv-mo__fields').find('input, textarea, select');
	$fields.on('blur', function () {
		if (this.value !== '' || $(this).hasClass('is-invalid')) {
			check(this);
		}
	});
	$form.on('input change', function () {
		sync();
		$fields.filter('.is-invalid').each(function () { check(this); });
	});

	var $submit = $('#wpgv_manual_submit');
	var submitText = $submit.text();
	$form.on('submit', function (event) {
		var $wrong = $fields.filter(function () { return !check(this); });
		if (!$source.val()) {
			event.preventDefault();
			$cards.addClass('is-invalid');
			$picker.find('[data-wpgv-card-error]').prop('hidden', false);
			goToCards();
		} else if ($wrong.length) {
			event.preventDefault();
			$wrong[0].focus({ preventScroll: true });
			$wrong[0].scrollIntoView({ block: 'center' });
		} else {
			// One click, one order: a second click while the PDF is made would create another one.
			$submit.prop('disabled', true).addClass('is-busy').text(i18n.saving);
			if (isDesigned()) {
				event.preventDefault();
				window.wpgvBusy.show();
				drawCard(function (picture, code) {
					$form.find('[name="card_picture"]').val(picture);
					$form.find('[name="card_code"]').val(code);
					$form[0].submit(); // Without a second submit event.
				}, function (text) {
					window.wpgvBusy.hide();
					release();
					window.wpgvBusy.notice(text, 'error');
				});
			}
		}
	});
	function release() {
		$submit.prop('disabled', false).removeClass('is-busy').text(submitText);
	}
	$(window).on('pageshow', release);

	// ---- Start ----------------------------------------------------------------------------

	$form.prop('noValidate', true);
	$source.attr({ tabindex: -1, 'aria-hidden': 'true' })
		.closest('.wpgv-mo__source').addClass('is-replaced').find('label').prop('hidden', true);
	$picker.add($summary).prop('hidden', false);
	filterCards();
	sync();
	if ($source.val()) {
		reachCard();
	}
})(jQuery);
