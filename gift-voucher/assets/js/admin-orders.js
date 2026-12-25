/** The Orders and order details pages: ask before an order changes, and copy a code or a payment reference. */
(function ($) {
	'use strict';

	var i18n = window.wpgvOrders || {};

	$('.wpgv-orders, .wpgv-vd').on('click', '[data-wpgv-confirm]', function (event) {
		if (!window.confirm($(this).attr('data-wpgv-confirm'))) {
			event.preventDefault();
		}
	});

	$('.wpgv-orders').on('click', '#doaction, #doaction2', function (event) {
		var $form = $(this).closest('form');
		var action = $form.find('select[name="' + (this.id === 'doaction2' ? 'action2' : 'action') + '"]').val();
		var count = $form.find('input[name="voucher_code[]"]:checked').length;
		if (action === 'bulk-delete' && count && !window.confirm(i18n.bulkDelete.replace('%d', count))) {
			event.preventDefault();
		}
	});

	// Copying without the clipboard API, which browsers offer on https only.
	function copyOldWay(text) {
		var $field = $('<textarea readonly></textarea>').val(text).css({ position: 'fixed', opacity: 0 }).appendTo('body');
		$field[0].select();
		var done = document.execCommand('copy');
		$field.remove();
		return done;
	}

	function showCopied($button, done) {
		$button.find('.wpgv-vd__copy-tip').remove();
		$button.trigger('focus').toggleClass('is-copied', done).toggleClass('is-copy-failed', !done)
			.append($('<span class="wpgv-vd__copy-tip is-visible" role="status"></span>').text(done ? i18n.copied : i18n.copyFailed));
		clearTimeout($button.data('timer'));
		$button.data('timer', setTimeout(function () {
			$button.removeClass('is-copied is-copy-failed').find('.wpgv-vd__copy-tip').remove();
		}, 1600));
	}

	$('.wpgv-orders, .wpgv-vd').on('click', '[data-wpgv-copy]', function () {
		var $button = $(this);
		var text = $button.attr('data-wpgv-copy');
		if (navigator.clipboard && window.isSecureContext) {
			navigator.clipboard.writeText(text).then(function () {
				showCopied($button, true);
			}, function () {
				showCopied($button, copyOldWay(text));
			});
		} else {
			showCopied($button, copyOldWay(text));
		}
	});
})(jQuery);
