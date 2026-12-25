jQuery(document).ready(function ($) {
    jQuery.extend(jQuery.validator.messages, {
        required: frontend_ajax_object.required,
        remote: frontend_ajax_object.remote,
        email: frontend_ajax_object.email,
        maxlength: jQuery.validator.format(frontend_ajax_object.maxlength),
        max: jQuery.validator.format(frontend_ajax_object.max),
        min: jQuery.validator.format(frontend_ajax_object.min)
    });

    var form = $("#voucher-multistep-form").show();
    form.steps({
        headerTag: "h3",
        bodyTag: "fieldset",
        transitionEffect: "slideLeft",
        // The title in its own span, so a phone can show the current one only.
        titleTemplate: '<span class="number">#index#</span> <span class="wpgv-step-title">#title#</span>',
        onStepChanging: function (event, currentIndex, newIndex) {
            // Always allow previous action even if the current form is not valid!
            if (currentIndex > newIndex) {
                return true;
            }
            // Needed in some cases if the user went back (clean up)
            if (currentIndex < newIndex) {
                // To remove error styles
                form.find(".body").eq(newIndex).find("label.error").remove();
                form.find(".body").eq(newIndex).find(".error").removeClass("error");
            }
            form.validate().settings.ignore = ":disabled,:hidden";
            return form.valid();
        },
        onStepChanged: function (event, currentIndex, priorIndex) {
            if (currentIndex === 1) {
                var template_id = wpgv_b64EncodeUnicode($('input[name=template_id]:checked').val());
                $.ajax({
                    url: frontend_ajax_object.ajaxurl,
                    type: "POST",
                    data: "action=wpgv_doajax_front_template&template_id=" + template_id,
                    success: function (data) {
                        $.each(data.images, function (key, value) {
                            $(".voucherstyle" + (parseInt(key) + 1) + " .cardImgTop img").attr('src', value);
                        });
                        $('.voucherBottomDiv h2').html(data.title);
                        $('.wpgv-itemtitle').html(data.title);
                        wpgv_apply_template_price(data);
                    }
                });
            }
            if (currentIndex === 3) {
                $('.wizard>.actions a[href="#finish"]').hide();

                var link = $('.voucherPreviewButton button').data('src'),
                    nonce = $('input[name=voucher_form_verify]').val(),
                    templates_id = wpgv_b64EncodeUnicode($('input[name=template_id]:checked').val()),
                    buying_for = wpgv_b64EncodeUnicode($('#buying_for').val()),
                    forName = wpgv_b64EncodeUnicode($('#voucherForName').val()),
                    fromName = wpgv_b64EncodeUnicode($('#voucherFromName').val()),
                    voucherValue = wpgv_b64EncodeUnicode($itempricespan.html()),
                    message = wpgv_b64EncodeUnicode($('#voucherMessage').val()),
                    expiry = wpgv_b64EncodeUnicode($('.expiryCard').val()),
                    code = wpgv_b64EncodeUnicode($('.codeCard').val()),
                    style = wpgv_b64EncodeUnicode($('#chooseStyle').val()),
                    fulllink = link + '?action=preview&nonce=' + nonce + '&template=' + templates_id + '&buying_for=' + buying_for + '&for=' + forName + '&from=' + fromName + '&value=' + voucherValue + '&message=' + message + '&expiry=' + expiry + '&code=' + code + '&style=' + style;
                $('.voucherPreviewButton button').data('fullurl', fulllink);
            }
        },
        onFinishing: function (event, currentIndex) {
            form.validate().settings.ignore = ":disabled";
            return form.valid();
        },
        onFinished: function (event, currentIndex) {
            alert(frontend_ajax_object.submitted);
        },
        labels: {
            finish: frontend_ajax_object.finish,
            next: frontend_ajax_object.next,
            previous: frontend_ajax_object.previous,
        }
    }).validate({
        // Under its field; "no card chosen" once above the cards; before a checkbox or radio.
        errorPlacement: function errorPlacement(error, element) {
            if (element.is('[name="template_id"]')) {
                error.attr('role', 'alert').addClass('wpgv-template-error');
                element.closest('fieldset').find('.voucher-row').first().before(error);
            } else if (element.is(':radio, :checkbox')) {
                element.before(error);
            } else {
                element.after(error);
            }
        },
        // The cards may fill the screen, with that message out of sight above them.
        invalidHandler: function (event, validator) {
            var $error = $('#template_id-error');
            if (validator.invalid.template_id && $error.is(':visible')) {
                var top = $error.offset().top - 120;
                if (top < $(window).scrollTop()) {
                    $('html, body').animate({ scrollTop: top }, 250);
                }
            }
        },
        rules: {
            template_id: {
                required: true,
            },
            acceptVoucherTerms: {
                required: true,
            },
        },
        messages: {
            template_id: {
                required: frontend_ajax_object.select_template
            },
            acceptVoucherTerms: {
                required: frontend_ajax_object.accept_terms,
            }
        }
    });
    jQuery.validator.addMethod("notEqual", function (value, element, param) {
        return this.optional(element) || value != $(param).val();
    }, frontend_ajax_object.not_equal_email);

    $('#chooseStyle').on('change', function () {
        $('.secondRightDiv').hide();
        $('.wizard>.content>.body.current').addClass('loading');
        setTimeout(function () {
            $('.wizard>.content>.body.current').removeClass('loading');
        }, 1000);
        $('.voucherstyle' + (parseInt($(this).val()) + 1)).show();

    });
    // On the radio, not the label: the keyboard chooses a card too, and the magnifier does not.
    form.on('change', 'input[name="template_id"]', function () {
        $('.sin-template label').removeClass('selectImage');
        $(this).closest('.sin-template').children('label').addClass('selectImage');
    });

    // Step 1: price sort, larger view, and the bar with the chosen card. Nothing here is sent.
    (function () {
        var $row = form.find('.voucher-row').has('.sin-template').first();
        var $bar = form.find('.wpgv-template-bar');
        if (!$row.length || !$bar.length) {
            return;
        }

        form.on('change', '.wpgv-template-sort-select', function () {
            var order = this.value;
            var $cards = $row.children('[data-position]').get();
            $cards.sort(function (a, b) {
                var one = parseFloat(a.getAttribute('data-price')), two = parseFloat(b.getAttribute('data-price'));
                if (order !== 'default' && isNaN(one) !== isNaN(two)) {
                    return isNaN(one) ? 1 : -1; // "Enter your amount" has no price: last
                }
                if (order !== 'default' && !isNaN(one) && one !== two) {
                    return order === 'asc' ? one - two : two - one;
                }
                return a.getAttribute('data-position') - b.getAttribute('data-position');
            });
            $row.append($cards);
        });

        // The button sits inside the card's label: it must not choose the card.
        form.on('click', '.wpgv-template-zoom', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var $button = $(this);
            var $close = $('<button type="button" class="wpgv-template-lightbox-close">&times;</button>').attr('aria-label', $button.attr('data-close-label'));
            var $box = $('<div class="wpgv-template-lightbox" role="dialog" aria-modal="true"></div>')
                .append($close, $('<img alt="">').attr('src', $button.attr('data-image')));
            var shut = function () {
                $box.remove();
                $(document).off('keydown.wpgvLightbox');
                $button.trigger('focus');
            };
            $box.on('click', shut);
            $(document).on('keydown.wpgvLightbox', function (event) {
                if (event.key === 'Escape') {
                    shut();
                } else if (event.key === 'Tab') {
                    event.preventDefault(); // Close is the only control
                    $close.trigger('focus');
                }
            });
            $('body').append($box);
            $close.trigger('focus');
        });

        // Hidden while the form's own Back / Next are on screen.
        var $actions = form.find('.actions');
        var actionsInView = false;
        var syncBar = function () {
            $bar.toggleClass('is-visible', $row.find('input:checked').length > 0 && !actionsInView);
        };
        form.on('change', 'input[name="template_id"]', function () {
            var $card = $(this).closest('.sin-template');
            var image = $card.find('.wpgv-template-media img').attr('src');
            $bar.find('.wpgv-template-bar-title').text($card.find('.wpgv-template-title').text());
            $bar.find('.wpgv-template-bar-price').text($card.find('.wpgv-template-price > span').text());
            $bar.find('.wpgv-template-bar-image').attr('src', image || '').toggle(Boolean(image));
            if ($bar.prop('hidden')) {
                $bar.prop('hidden', false);
                $bar[0].offsetWidth; // so that it slides in
            }
            syncBar();
        });
        if ($actions.length && 'IntersectionObserver' in window) {
            new IntersectionObserver(function (entries) {
                actionsInView = entries[entries.length - 1].isIntersecting;
                syncBar();
            }).observe($actions[0]);
        }
        $bar.on('click', '.wpgv-template-bar-next', function () {
            $actions.find('a[href="#next"]').trigger('click');
        });
    })();

    var $autoyourname = $('#autoyourname'),
        $wpgv_total_price = $('#total_price'),
        $website_commission_price = $('#website_commission_price'),
        $shipping = $('#shipping'),
        $shippingbox = $('.order_details_preview .wpgv_shipping_box'),
        $totalbox = $('.order_details_preview .wpgv_total_box'),
        $itempricespan = $("#itemprice span"),
        $shippingpricespan = $("#shippingprice span"),
        $voucherPaymentButtonSpan = $("#voucherPaymentButton span"),
        $totalpricespan = $("#totalprice span");
    $('#voucherForName').on('input blur', function () {
        var dInput = this.value;
        $(".forNameCard").val(dInput);
        $(".voucherYourNameInfo").html(dInput);
        $autoyourname.html(dInput);
    });
    $('#voucherFromName').on('input blur', function () {
        var dInput = this.value;
        $(".fromNameCard").val(dInput);
        $(".voucherReceiverInfo").html(dInput);
    });
    // A template with a price set in admin: Voucher Value is filled in and locked,
    // and the order total uses the price the customer pays (Special Price when
    // set). A template without one: the field is the customer's, as before. The
    // server enforces the same rule; this only keeps the form honest about it.
    var $voucherAmount = $('#voucherAmount'),
        $fixedNote = $voucherAmount.closest('.form-group').find('.wpgv-fixed-value-note'),
        $minNote = $voucherAmount.closest('.form-group').find('.wpgv-min-note'),
        amountLimits = { min: $voucherAmount.attr('min'), max: $voucherAmount.attr('max') };

    function wpgv_apply_template_price(data) {
        var locked = $voucherAmount.prop('readonly');
        if (data && data.open_price === false) {
            var price = parseFloat(data.price).toFixed(2),
                pay = parseFloat(data.pay).toFixed(2),
                total = (parseFloat(pay) + parseFloat($website_commission_price.data('price'))).toFixed(2);
            // A fixed price may sit outside the customer range, so drop min/max.
            // Remember the price paid first: the input handler below reads it.
            $voucherAmount.data('wpgv-pay', pay);
            $voucherAmount.removeAttr('min').removeAttr('max').prop('readonly', true)
                .addClass('wpgv-locked').val(price).trigger('input');
            $voucherAmount.removeClass('error').siblings('label.error').remove();
            $itempricespan.html(pay);
            $wpgv_total_price.val(total);
            $totalpricespan.html(total);
            $voucherPaymentButtonSpan.html(total);
            $fixedNote.text(pay !== price
                ? String($fixedNote.data('special')).replace('%s', data.pay_label)
                : $fixedNote.data('fixed')).show();
            $minNote.hide();
        } else {
            $voucherAmount.removeData('wpgv-pay');
            $voucherAmount.attr('min', amountLimits.min).attr('max', amountLimits.max)
                .prop('readonly', false).removeClass('wpgv-locked');
            // Coming from a priced template, do not leave its price as if typed.
            if (locked) {
                $voucherAmount.val('').trigger('input');
            }
            $fixedNote.hide();
            $minNote.show();
        }
    }

    $('#voucherAmount').on('input blur', function () {
        // The voucher card always shows the value. The price is the value, except
        // on a locked template with a Special Price: a locked field can still be
        // focused, and its blur used to put the full value back into the total.
        var dInput = this.value,
            locked = $(this).prop('readonly') && $(this).data('wpgv-pay') !== undefined,
            charge = locked ? $(this).data('wpgv-pay') : dInput,
            totalprice = parseFloat(charge) + parseFloat($website_commission_price.data('price'));
        if (locked) {
            totalprice = totalprice.toFixed(2);
        }
        $(".voucherValueCard").val(dInput);
        $(".voucherAmountInfo span").html(dInput);
        $wpgv_total_price.val(totalprice);
        $itempricespan.html(charge);
        $totalpricespan.html(totalprice);
        $voucherPaymentButtonSpan.html(totalprice);
    });
    $('#voucherMessage').on('input blur', function () {
        var dInput = this.value;
        $('.maxchar').html(frontend_ajax_object.total_character + ": " + (this.value.length));
        $(".personalMessageCard").val(dInput);
        $(".voucherMessageInfo").html(dInput);
    });

    // Fill voucher message when clicking on quote suggestion items
    jQuery(document).on('click', '#voucher-multistep-form .voucher-quotes li', function (e) {
        e.preventDefault();
        var text = jQuery(this).text().trim();
        if (!text) return;
        jQuery('#voucherMessage').val(text).trigger('input').trigger('change').trigger('keyup');
        // highlight active in quotes list
        jQuery('#voucher-multistep-form .voucher-quotes li').removeClass('active');
        jQuery(this).addClass('active');
    });

    // Show more quotes (reveal 5 per click)
    jQuery(document).on('click', '#voucher-multistep-form .voucher-quotes .show-more-quotes', function (e) {
        e.preventDefault();
        var $btn = jQuery(this);
        var step = parseInt($btn.data('step'), 10) || 5;
        var shown = parseInt($btn.data('shown'), 10) || 5;
        var $container = $btn.closest('.voucher-quotes');
        var $items = $container.find('li.quote-item');
        var total = $items.length;

        var nextMax = Math.min(shown + step, total);
        $items.each(function (idx) {
            if (idx < nextMax) {
                jQuery(this).show();
            }
        });

        $btn.data('shown', nextMax);
        if (nextMax >= total) {
            $btn.hide();
        }
    });
    $('#voucherFirstName').on('input blur', function () {
        var dInput = this.value;
        $(".voucherFirstNameInfo").html(dInput);
    });
    $('#voucherLastName').on('input blur', function () {
        var dInput = this.value;
        $(".voucherLastNameInfo").html(dInput);
    });
    $('#voucherEmail').on('input blur', function () {
        var dInput = this.value;
        $(".voucherEmailInfo").html(dInput);
    });
    $('#voucherAddress').on('input blur', function () {
        var dInput = this.value;
        $(".voucherAddressInfo").html(dInput);
    });
    $('#voucherPincode').on('input blur', function () {
        var dInput = this.value;
        $(".voucherPincodeInfo").html(dInput);
    });
    $('#shipping_email').on('input blur', function () {
        var dInput = this.value;
        $(".voucherShippingEmailInfo").html(dInput);
    });
    $('#voucherPayment').on('change', function () {
        var dInput = this.value;
        $(".voucherPaymentInfo").html($('#voucherPayment option:selected').html());
    });
    $('#voucher-multistep-form.wizard>.steps a').on('click', function (e) {
        e.preventDefault();
        return false;
    });
    $(".voucherPaymentInfo").html($('#voucherPayment option:selected').html());
    $('.codeCard').val(Math.floor(1000000000000000 + Math.random() * 9000000000000000));

    $('.buying-options div').on('click', function (e) {
        $('.buying-options div').removeClass('selected');
        $(this).addClass('selected');
        $('#buying_for').val($(this).data('value'));
        if ($(this).data('value') == 'yourself') {
            $('#voucherFromName').closest('.form-group').fadeOut();
            $('.nameFormRight').css('opacity', 0);
            $('.voucherReceiverInfo').closest('.half').hide();
            $('#shipping_email').closest('.form-group').addClass('mailhidden');
            $('.shippingasemail').addClass('mailhidden');
        } else {
            $('#voucherFromName').closest('.form-group').fadeIn();
            $('.voucherReceiverInfo').closest('.half').show();
            $('.nameFormRight').css('opacity', 1);
            $('#shipping_email').closest('.form-group').removeClass('mailhidden');
            $('.shippingasemail').removeClass('mailhidden');
        }
    });
    if ($('#buying_for').val() == 'yourself') {
        $('#voucherFromName').closest('.form-group').fadeOut();
        $('.nameFormRight').css('opacity', 0);
        $('.voucherReceiverInfo').closest('.half').hide();
        $('#shipping_email').closest('.form-group').addClass('mailhidden');
        $('.shippingasemail').addClass('mailhidden');
    } else {
        $('#voucherFromName').closest('.form-group').fadeIn();
        $('.voucherReceiverInfo').closest('.half').show();
        $('.nameFormRight').css('opacity', 1);
        $('#shipping_email').closest('.form-group').removeClass('mailhidden');
        $('.shippingasemail').removeClass('mailhidden');
    }
    $('.shipping-options div').on('click', function (e) {
        $('.shipping-options div').removeClass('selected');
        $(this).addClass('selected');
        $shipping.val($(this).data('value'));
        var $shipping_method_wrapper = $('#shipping_method').closest('.form-group');
        var $totalprice = 0;
        if ($(this).data('value') == 'shipping_as_post') {
            $('#shipping_email').closest('.form-group').hide();
            $('.wpgv-post-data').show();
            $shippingbox.css('display', 'flex');
            $totalbox.css('display', 'flex');
            $shipping_method_wrapper.show();
            $shippingpricespan.html($shipping_method_wrapper.find(':nth-child(2)').data('value'));
            $shipping_method_wrapper.find(':nth-child(2) input').prop("checked", true);
            $totalprice = (parseFloat($itempricespan.html()) + parseFloat($shippingpricespan.html()) + parseFloat($website_commission_price.data('price')));
            $totalpricespan.html($totalprice);
            $voucherPaymentButtonSpan.html($totalprice);
            $wpgv_total_price.val($totalprice);
            // $('.voucherValueCard').val($totalprice);
            // $(".voucherAmountInfo span").html($totalprice);
            $('.shippingaspost').show();
            $('.shippingasemail').hide();
            $('.voucherShippingInfo').html(frontend_ajax_object.via_post);
            $('.voucherShippingMethodInfo').html($shipping_method_wrapper.find(':nth-child(2)').text());
        } else {
            $('#shipping_email').closest('.form-group').show();
            $('.wpgv-post-data').hide();
            $totalprice = (parseFloat($itempricespan.html()) + parseFloat($website_commission_price.data('price')));
            $shipping_method_wrapper.hide();
            $shippingbox.hide();
            $totalpricespan.html($totalprice);
            // $totalbox.hide();
            $wpgv_total_price.val($totalprice);
            $voucherPaymentButtonSpan.html($totalprice);
            // $('.voucherValueCard').val($itempricespan.html());
            // $(".voucherAmountInfo span").html($itempricespan.html());
            $('.shippingaspost').hide();
            $('.shippingasemail').show();
            $('.voucherShippingInfo').html(frontend_ajax_object.via_email);
        }
    });

    $('input[name="shipping_method"]').on('change', function () {
        var $shippingprice = $(this).closest('label').data('value');
        var $totalprice = (parseFloat($itempricespan.html()) + parseFloat($website_commission_price.data('price')) + parseFloat($shippingprice));
        $shippingpricespan.html($shippingprice);
        $totalpricespan.html($totalprice);
        $voucherPaymentButtonSpan.html($totalprice);
        $wpgv_total_price.val($totalprice);
        // $('.voucherValueCard').val($totalprice);
        // $(".voucherAmountInfo span").html($totalprice);
        $('.voucherShippingMethodInfo').html($(this).closest('label').text());
    });
    $('.voucherPreviewButton button').on('click', function () {
        var $url = $(this).data('fullurl');
        window.open($url, '_blank');
    });

    $('#voucherPaymentButton').on('click', function () {

        var $btn = $(this);

        // Prevent duplicate submissions: if already clicked, ignore subsequent clicks
        if ($btn.hasClass('clicked')) {
            return false;
        }

        if (!$('input[name=acceptVoucherTerms]').is(':checked')) {
            alert(frontend_ajax_object.accept_terms);
            return false;
        }

        // Mark button as clicked and disable it to prevent multiple submissions
        $btn.addClass('clicked').prop('disabled', true);

        // Disable all form controls inside the voucher form to prevent any interaction
        if (typeof form !== 'undefined' && form && form.length) {
            form.find('input,select,textarea,button').prop('disabled', true);
        } else {
            $('#voucher-multistep-form').find('input,select,textarea,button').prop('disabled', true);
        }

        var nonce = $('input[name=voucher_form_verify]').val();
        var templates_id = $('input[name=template_id]:checked').val();
        var buying_for = $('#buying_for').val();
        var forName = $('#voucherForName').val();
        var fromName = $('#voucherFromName').val();
        var voucherValue = $itempricespan.text();
        var message = $('#voucherMessage').val();
        var shipping = $('#shipping').val();
        var shipping_email = $('#shipping_email').val();
        var firstName = $('#voucherFirstName').val();
        var lastName = $('#voucherLastName').val();
        var email = $('#voucherEmail').val();
        var address = $('#voucherAddress').val();
        var pincode = $('#voucherPincode').val();
        var shipping_method = $('input[name=shipping_method]:checked').val();
        var paymentMethod = $('#voucherPayment').val();
        var expiry = $('.expiryCard').val();
        var style = $('#chooseStyle').val();
        var code = $('.codeCard').val();

        // Back to a usable form: nothing was ordered, so pressing Pay again is safe.
        function unlockVoucherForm() {
            $('#voucherPaymentButton').removeClass('clicked').prop('disabled', false);
            if (typeof form !== 'undefined' && form && form.length) {
                form.find('input,select,textarea,button').prop('disabled', false);
            } else {
                $('#voucher-multistep-form').find('input,select,textarea,button').prop('disabled', false);
            }
        }

        function sendVoucherOrder(nonce, retried) {
            $.ajax({
                url: frontend_ajax_object.ajaxurl,
                type: "POST",
                data: {
                    action: 'wpgv_doajax_voucher_pdf_save_func',
                    nonce: nonce,
                    template: templates_id,
                    buying_for: buying_for,
                    for: forName,
                    from: fromName,
                    value: voucherValue,
                    message: message,
                    expiry: expiry,
                    code: code,
                    shipping: shipping,
                    shipping_email: shipping_email,
                    firstname: firstName,
                    lastname: lastName,
                    email: email,
                    address: address,
                    pincode: pincode,
                    shipping_method: shipping_method,
                    style: style,
                    paymentmethod: paymentMethod
                },
                beforeSend: function (xhr) {
                    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
                },
                success: function (response) {
                    if (response.success) {
                        if (response.data.approve_link) {
                            window.location = response.data.approve_link;
                        } else {
                            alert("No redirect link found.");
                        };
                    } else if (response.data.nonce_expired && !retried) {
                        // The page outlived its token: get a fresh one and send once more.
                        $.post(frontend_ajax_object.ajaxurl, { action: 'wpgv_refresh_form_nonce', form: 'voucher' }).done(function (fresh) {
                            if (fresh && fresh.success) {
                                $('input[name=voucher_form_verify]').val(fresh.data.nonce);
                                sendVoucherOrder(fresh.data.nonce, true);
                            } else {
                                alert(response.data.message);
                                unlockVoucherForm();
                            }
                        }).fail(function () {
                            alert(response.data.message);
                            unlockVoucherForm();
                        });
                    } else if (response.data.order_kept) {
                        // The order stays as Pending; another press would add a second one, so the form stays locked.
                        alert(response.data.message + ' ' + frontend_ajax_object.reload_to_retry);
                    } else {
                        alert(response.data.message);
                        unlockVoucherForm();
                    }
                },
                error: function () {
                    alert(frontend_ajax_object.error_occur);
                    // Remove clicked state and re-enable the button and all form controls so user can try again
                    unlockVoucherForm();
                }
            });
        }

        sendVoucherOrder(nonce, false);
    });
    $('#voucher-multistep-form').ajaxStart(function () { $('.wizard>.content>.body.current').addClass('loading'); })
        .ajaxStop(function () { $('.wizard>.content>.body.current').removeClass('loading'); });

    $('#voucherMessage').on('keydown', function (e) {
        newLines = $(this).val().split("\n").length;
        if (e.keyCode == 13 && newLines >= 3) {
            return false;
        }
    });
});

function wpgv_b64EncodeUnicode(str) {
    return btoa(encodeURIComponent(str).replace(/%([0-9A-F]{2})/g, function (match, p1) {
        return String.fromCharCode(parseInt(p1, 16))
    }))
}

function wpgv_b64DecodeUnicode(str) {
    return decodeURIComponent(Array.prototype.map.call(atob(str), function (c) {
        return '%' + ('00' + c.charCodeAt(0).toString(16)).slice(-2)
    }).join(''))
}