(function ($) {
	var i18n = (window.WPGiftAjax && window.WPGiftAjax.messages) || {};

	$(document).on('click', '.wpgv-secret-toggle', function () {
		var $button = $(this);
		var $input = $('#' + $button.attr('aria-controls'));
		var show = $input.attr('type') === 'password';
		var label = show ? i18n.hideKey : i18n.showKey;

		$input.attr('type', show ? 'text' : 'password');
		$button.attr({ 'aria-label': label, title: label });
		$button.find('.dashicons').toggleClass('dashicons-visibility', !show).toggleClass('dashicons-hidden', show);
	});

	$('.wpgv-color-input').wpColorPicker({
		change: function (event, ui) {
			$(this).trigger('wpgvcolor', [ui.color.toString()]);
		}
	});

	$('.wpgiftv-row .nav-tab').on('click', function (e) {
		e.preventDefault();
		$('.wpgiftv-row .nav-tab').removeClass('nav-tab-active');
		$(this).addClass('nav-tab-active');
		var tab = $(this).attr('href');
		$('.wpgiftv-row .tab-content').removeClass('tab-content-active');
		$(tab).addClass('tab-content-active');
	});

})(jQuery);

function redeemVoucher(voucher_id) {
	var voucher_amount = jQuery('#voucher_amount' + voucher_id).val();
	var config = window.WPGiftAjax || {};
	var messages = config.messages || {};
	var requestUrl = config.ajaxurl || window.ajaxurl;

	if (!voucher_amount || isNaN(parseFloat(voucher_amount)) || parseFloat(voucher_amount) <= 0) {
		alert(messages.invalidAmount || 'Please enter a valid gift card amount.');
		return;
	}

	var data = {
		'action': 'wpgv_redeem_voucher',
		'voucher_id': voucher_id,
		'voucher_amount': voucher_amount,
		'nonce': config.redeemNonce || '',
	};

	jQuery.post(requestUrl, data)
		.done(function (response) {
			if (response && response.success) {
				alert((messages.successPrefix || 'Gift card updated:') + ' ' + response.data.message);
				window.location.reload();
				return;
			}

			var errorMessage = response && response.data && response.data.message
				? response.data.message
				: (messages.requestFailed || 'Request failed. Please try again.');
			alert(errorMessage);
		})
		.fail(function (xhr) {
			var response = xhr && xhr.responseJSON ? xhr.responseJSON : null;
			var errorMessage = response && response.data && response.data.message
				? response.data.message
				: (messages.requestFailed || 'Request failed. Please try again.');
			alert(errorMessage);
		});
}

(function () {
	var container = document.getElementById('wpgv-quotes-list');
	var addBtn = document.getElementById('wpgv-add-quote');
	if (!container || !addBtn) { return; }
	addBtn.addEventListener('click', function () {
		var row = document.createElement('li');
		var remove = container.getAttribute('data-remove');
		row.className = 'wpgv-quote-row';
		row.innerHTML = '<input type="text" name="wpgv_quotes_item[]" value="" class="regular-text" />' +
			'<button class="button-link wpgv-remove-quote" type="button"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>';
		row.lastChild.setAttribute('aria-label', remove);
		row.lastChild.title = remove;
		container.appendChild(row);
		row.firstChild.focus();
	});
	container.addEventListener('click', function (e) {
		var button = e.target.closest('.wpgv-remove-quote');
		if (button) { button.closest('.wpgv-quote-row').remove(); }
	});
})();

/** The page loads again with a message; the short wait lets the green line next to the button be seen. */
function wpgv_regen_done(voucherId) {
	var url = new URL(window.location.href);
	if (url.searchParams.get('page') === 'view-voucher-details') {
		url.searchParams.delete('wpgv_timeline_note');
		url.searchParams.set('wpgv_updated', 'pdf');
	} else {
		url.searchParams.set('wpgv_done', 'pdf');
		url.searchParams.set('wpgv_order', voucherId);
	}
	url.hash = '';
	setTimeout(function () { window.location.href = url.toString(); }, 500);
}

function wpgv_regen_failed($msg, text) {
	$msg.css('color', 'red').text(text).show();
	window.wpgvBusy.hide();
	window.wpgvBusy.notice(text, 'error');
}

// Regenerate Modern Giftcard PDF — Purchase History admin page
// Full Konva canvas render → PNG capture → server PDF write
jQuery(document).on('click', '.wpgv-regen-pdf-btn', function () {
	var $btn = jQuery(this);
	var $msg = $btn.siblings('.wpgv-regen-pdf-msg');
	var voucherId = $btn.data('voucher-id');
	var nonce = $btn.data('nonce');

	$btn.prop('disabled', true).text('Loading...');
	$msg.hide().text('');
	window.wpgvBusy.show();

	// Step 1: fetch all order + template data from server
	jQuery.ajax({
		url: ajaxurl,
		type: 'POST',
		data: { action: 'wpgv_admin_get_voucher_regen_data', voucher_id: voucherId, nonce: nonce },
		success: function (resp) {
			if (!resp || !resp.success) {
				var errMsg = (resp && resp.data && resp.data.message) ? resp.data.message : 'Failed to load order data.';
				wpgv_regen_failed($msg, errMsg);
				$btn.prop('disabled', false).text('Regenerate PDF');
				return;
			}
			$btn.text('Rendering...');
			wpgv_regen_render_canvas(resp.data, voucherId, nonce, $btn, $msg);
		},
		error: function () {
			wpgv_regen_failed($msg, 'Request failed. Please try again.');
			$btn.prop('disabled', false).text('Regenerate PDF');
		}
	});
});

// Regenerate Standard Giftcard PDF (admin-only)
jQuery(document).on('click', '.wpgv-regen-standard-pdf-btn', function () {
	var $btn = jQuery(this);
	var $msg = $btn.siblings('.wpgv-regen-standard-pdf-msg');
	var voucherId = $btn.data('voucher-id');
	var nonce = $btn.data('nonce');

	$btn.prop('disabled', true).text('Working...');
	$msg.hide().text('');
	window.wpgvBusy.show();

	jQuery.ajax({
		url: ajaxurl,
		type: 'POST',
		data: {
			action: 'wpgv_admin_regenerate_standard_pdf',
			voucher_id: voucherId,
			nonce: nonce
		},
		success: function (resp) {
			if (resp && resp.success) {
				$msg.css('color', 'green').text(resp.data.message || 'PDF regenerated successfully.').show();
				wpgv_regen_done(voucherId);
			} else {
				var errMsg = (resp && resp.data && resp.data.message) ? resp.data.message : 'Standard PDF regeneration failed.';
				wpgv_regen_failed($msg, errMsg);
			}
		},
		error: function () {
			wpgv_regen_failed($msg, 'Request failed. Please try again.');
		},
		complete: function () {
			$btn.prop('disabled', false).text('Regenerate PDF');
		}
	});
});

/** Draw the card of an order and send the picture to the server, which makes the PDF from it. */
function wpgv_regen_render_canvas(data, voucherId, nonce, $btn, $msg) {
	wpgv_draw_card(data, function (imageData) {
		jQuery.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'wpgv_admin_regenerate_modern_pdf',
				voucher_id: voucherId,
				nonce: nonce,
				canvas_data: imageData
			},
			success: function (resp) {
				if (resp && resp.success) {
					$msg.css('color', 'green').text(resp.data.message || 'PDF regenerated successfully.').show();
					wpgv_regen_done(voucherId);
				} else {
					var errMsg = (resp && resp.data && resp.data.message) ? resp.data.message : 'PDF regeneration failed.';
					wpgv_regen_failed($msg, errMsg);
				}
			},
			error: function () {
				wpgv_regen_failed($msg, 'PDF generation request failed. Try again.');
			},
			complete: function () {
				$btn.prop('disabled', false).text('Regenerate PDF');
			}
		});
	}, function (text) {
		wpgv_regen_failed($msg, text);
		$btn.prop('disabled', false).text('Regenerate PDF');
	});
}

/**
 * Draw the card the way the [wpgv_giftcard] form does (showTemplateGiftCard() in
 * voucher-template-script.js), filled with the data of wpgv_get_card_drawing().
 * Calls done(picture as a data URL) or failed(text).
 */
function wpgv_draw_card(data, done, failed) {
	function fail(text) {
		jQuery('#wpgv-regen-wrap').remove();
		failed(text);
	}

	if (typeof Konva === 'undefined') {
		fail('Konva.js not loaded.');
		return;
	}

	var jsonData = null;
	try {
		jsonData = (typeof data.json === 'string') ? JSON.parse(data.json) : data.json;
	} catch (e) {
		jsonData = null;
	}
	if (!jsonData || typeof jsonData !== 'object') {
		fail('No template JSON found for this order.');
		return;
	}

	// Off-screen container (positioned far away, not display:none, so Konva can render)
	var containerId = 'wpgv-regen-offscreen';
	jQuery('#wpgv-regen-wrap').remove();
	jQuery('body').append(
		'<div id="wpgv-regen-wrap" style="position:fixed;top:-99999px;left:-99999px;pointer-events:none;visibility:hidden;" aria-hidden="true">' +
		'<div id="' + containerId + '"></div>' +
		'</div>'
	);

	var stage;
	try {
		stage = Konva.Node.create(jsonData, containerId);
	} catch (e) {
		fail('Konva stage creation failed: ' + e.message);
		return;
	}

	// The order's values, under the shape ids the card templates use.
	var texts = {
		gift_title_company: data.company_name,
		giftcard_date_gift_label: data.date_of,
		giftcard_date_gift_input: data.expiry,
		giftto_label: data.giftto,
		giftfrom_label: data.giftfrom,
		giftcard_email: data.email,
		giftcard_website: data.web,
		giftto_input: data.to_name,
		giftfrom_input: data.from_name,
		giftcard_monney: data.amount_text,
		giftcard_monney_label: data.value_text,
		giftcard_des: data.message,
		giftcard_counpon_label: data.counpon,
		giftcard_counpon: data.couponcode,
		giftcard_note: data.notice
	};
	jQuery.each(texts, function (id, value) {
		var node = stage.findOne('#' + id);
		if (node) {
			node.text(value === null || value === undefined ? '' : String(value));
			node.fontFamily('Poppins');
			node.draggable(false);
		}
	});

	function capture() {
		stage.draw();
		var imageData;
		try {
			imageData = stage.toDataURL({ pixelRatio: 1.5 });
		} catch (e) {
			fail('The card picture could not be captured: ' + e.message);
			return;
		}
		jQuery('#wpgv-regen-wrap').remove();
		done(imageData);
	}

	// Like the form, every image of the template shows the card picture over the whole card.
	function drawPicture() {
		var images = stage.find('Image');
		if (!images.length || !data.image_url) {
			capture();
			return;
		}
		var picture = new window.Image();
		picture.crossOrigin = 'anonymous';
		picture.onload = function () {
			images.forEach(function (node) {
				node.image(picture);
				node.width(stage.width());
				node.height(stage.height());
			});
			capture();
		};
		picture.onerror = function () {
			fail('The card picture could not be loaded.');
		};
		picture.src = data.image_url;
	}

	// The card's text is set in Poppins, as on the form. The font is fetched only now, and at most
	// three seconds are spent on it: without it the card is drawn in a fallback font, never left hanging.
	wpgv_regen_load_card_font().then(drawPicture);
}

function wpgv_regen_load_card_font() {
	var fontsReady = new Promise(function (resolve) {
		var url = (typeof WPGiftAjax !== 'undefined') ? WPGiftAjax.cardFontCss : '';
		if (!url || !document.fonts || !document.fonts.load) {
			resolve();
			return;
		}
		var load = function () {
			// Every weight the card templates use; a missing one would be drawn in a serif font.
			Promise.all(['300', '400', '500', '600', '700', '800'].map(function (weight) {
				return document.fonts.load(weight + ' 16px Poppins');
			})).then(resolve, resolve);
		};
		var link = document.getElementById('wpgv-regen-card-font');
		if (link) {
			load();
			return;
		}
		link = document.createElement('link');
		link.id = 'wpgv-regen-card-font';
		link.rel = 'stylesheet';
		link.href = url;
		link.onload = load;
		link.onerror = function () { resolve(); };
		document.head.appendChild(link);
	});
	var timeout = new Promise(function (resolve) { setTimeout(resolve, 3000); });
	return Promise.race([fontsReady, timeout]);
}

// Add Order page: show the recipient fields only for "Someone else", fill in a fixed price.
(function ($) {
	var $form = $('#wpgv-manual-order');
	if (!$form.length) { return; }
	function toggleRecipient() {
		var forSomeone = $form.find('input[name="buying_for"]:checked').val() !== 'yourself';
		$form.find('.wpgv-manual-recipient').toggle(forSomeone)
			.find('input').prop('required', forSomeone);
	}
	$form.on('change', 'input[name="buying_for"]', toggleRecipient);
	$('#wpgv_manual_source').on('change', function () {
		var price = $(this).find(':selected').data('price');
		if (price !== '' && price !== undefined) { $('#wpgv_manual_amount').val(price); }
	});
	toggleRecipient();
})(jQuery);
