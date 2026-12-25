/** The order details page: save the amount, the expiry date and the order note, and filter the timeline. */
(function ($) {
	'use strict';

	var i18n = window.wpgvOrderDetails || {};
	var $page = $('#voucher-details');

	// Each button sends one field to its handler in edit-order-voucher.php.
	function field(input, button, action, key, notice) {
		var $input = $(input);
		var $button = $(button);
		var stored = $input.val();

		function sync() {
			$button.prop('disabled', $input.val() === stored);
		}

		function save() {
			var $error = $input.closest('.wpgv-vd__field, .wpgv-vd__panel').find('.wpgv-vd__error');
			var data = { action: action, voucher_id: $page.data('voucher-id'), security: $('#' + action + '_nonce').val() };
			data[key] = $input.val();
			$error.prop('hidden', true);
			$button.prop('disabled', true);
			window.wpgvBusy.show();
			$.post(window.ajaxurl, data).done(function (response) {
				if (response && response.success) {
					window.location.href = $page.data('url') + '&wpgv_updated=' + notice;
				} else {
					fail();
				}
			}).fail(fail);

			function fail() {
				window.wpgvBusy.hide();
				$error.text(i18n.failed).prop('hidden', false);
				$button.prop('disabled', false);
			}
		}

		$input.on('input', sync);
		$button.on('click', save);
		if ($input.is('input')) {
			$input.on('keydown', function (event) {
				if (event.key === 'Enter' && !$button.prop('disabled')) {
					save();
				}
			});
		}
		sync();
	}

	field('#data-price', '.btn-update-price', 'update_voucher_price', 'data_price', 'price');
	field('#datepicker', '.btn-update-date', 'update_voucher_date', 'new_date', 'date');
	field('#data-note', '.btn-update-note', 'update_voucher_note', 'data_note', 'note');

	// The calendar writes the date in the format of the Settings page. A format with other parts
	// than day, month and year numbers has no calendar; its date is typed.
	var $date = $('#datepicker');
	var format = String($date.data('format') || '');
	var $calendar = $('.wpgv-vd__calendar');
	var calendarDate = $('.wpgv-vd__calendar-date')[0];
	if (calendarDate && calendarDate.showPicker && /^[^a-zA-Z\\]*([djmnyY][^a-zA-Z\\]*)+$/.test(format)) {
		$calendar.prop('hidden', false).on('click', function () {
			calendarDate.showPicker();
		});
		$(calendarDate).on('change', function () {
			var parts = this.value.split('-');
			if (parts.length !== 3) {
				return;
			}
			var values = { Y: parts[0], y: parts[0].slice(-2), m: parts[1], n: String(+parts[1]), d: parts[2], j: String(+parts[2]) };
			$date.val(format.replace(/[djmnyY]/g, function (part) {
				return values[part];
			})).trigger('input');
		});
	}

	$('.wpgv-feed').on('click', '[data-wpgv-feed-filter]', function () {
		var kind = $(this).attr('data-wpgv-feed-filter');
		var $feed = $(this).closest('.wpgv-feed');
		$feed.find('[data-wpgv-feed-filter]').removeClass('is-active').attr('aria-pressed', 'false');
		$(this).addClass('is-active').attr('aria-pressed', 'true');
		$feed.find('.wpgv-feed__item').each(function () {
			this.hidden = kind !== 'all' && $(this).attr('data-wpgv-kind') !== kind;
		});
		$feed.find('.wpgv-feed__day').each(function () {
			this.hidden = !$(this).find('.wpgv-feed__item:not([hidden])').length;
		});
	});

	// The note box is one line until it is used.
	var $note = $('.wpgv-vd__note');
	var $text = $note.find('textarea');
	function collapse(closed) {
		$note.toggleClass('is-collapsed', closed && !$.trim($text.val()));
	}
	collapse(true);
	$note.on('focusin', function () {
		collapse(false);
	}).on('focusout', function (event) {
		if (!event.relatedTarget || !$.contains($note[0], event.relatedTarget)) {
			collapse(true);
		}
	});
})(jQuery);
