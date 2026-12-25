/* The Gift Cards screens: the pictures of a card, and the status links above the list. */
jQuery(function ($) {
    'use strict';

    // Pictures: the hidden field holds the attachment id that is saved with the card.
    function show($image, id, url) {
        $image.find('.wpgv-gc-image__id').val(id);
        $image.find('.wpgv-gc-image__preview img').attr('src', url).prop('hidden', !url);
        $image.find('.wpgv-gc-image__clear').prop('hidden', !id);
    }

    $(document).on('click', '.wpgv-gc-image__pick', function () {
        var $image = $(this).closest('.wpgv-gc-image');
        var frame = wp.media({
            title: wpgvGiftCards.pickTitle,
            button: { text: wpgvGiftCards.pickButton },
            library: { type: 'image' },
            multiple: false
        });
        frame.on('select', function () {
            var file = frame.state().get('selection').first().toJSON();
            var extension = (file.url || '').split('.').pop().toLowerCase();
            // The PDF cannot use other formats, and the server drops them too.
            if ($.inArray(file.mime, ['image/jpeg', 'image/png']) === -1 && $.inArray(extension, ['jpg', 'jpeg', 'png']) === -1) {
                window.alert(wpgvGiftCards.wrongType);
                return;
            }
            show($image, file.id, file.sizes && file.sizes.medium ? file.sizes.medium.url : file.url);
        });
        frame.open();
    });

    $(document).on('click', '.wpgv-gc-image__clear', function () {
        var $image = $(this).closest('.wpgv-gc-image');
        show($image, '', '');
        $image.find('.wpgv-gc-image__pick').trigger('focus');
    });

    // The design of the card: one orientation at a time.
    var $picker = $('.wpgv-style-picker');
    if ($picker.length) {
        var $groups = $picker.find('.wpgv-style-group');
        var $tabs = $('<div class="wpgv-style-tabs"></div>');

        var openGroup = function (group) {
            $groups.each(function () { this.hidden = this !== group; });
            $tabs.children().each(function (i) { $(this).attr('aria-pressed', String($groups[i] === group)); });
        };
        $groups.each(function () {
            var group = this;
            $('<button type="button"></button>')
                .text($(group).find('.wpgv-style-group__title').text())
                .append($('<span></span>').text($(group).find('.wpgv-style-option').length))
                .on('click', function () { openGroup(group); })
                .appendTo($tabs);
        });
        // The same picture frame and magnifier as the cards on Add Order.
        $picker.find('.wpgv-style-option__thumb').each(function () {
            $(this)
                .prepend($('<span class="wpgv-mo__backdrop" aria-hidden="true"></span>').css('background-image', 'url("' + $(this).find('img').attr('src') + '")'))
                .append($('<button type="button" class="wpgv-mo__zoom"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M21 21l-4.5-4.5M11 8v6M8 11h6"/></svg></button>').attr('aria-label', wpgvGiftCards.zoom));
        });
        $groups.first().before($tabs);
        $picker.closest('table').addClass('has-tabs');
        openGroup($picker.find('.wpgv-style-option__radio:checked').closest('.wpgv-style-group')[0] || $groups[0]);
    }

    // All, Mine, Published ...: chips without the "|" and the brackets around the numbers.
    var $views = $('.wpgv-gc-screen .subsubsub');
    $views.find('.count').text(function (i, text) { return text.replace(/[()]/g, '').trim(); });
    $views.find('li').contents().filter(function () {
        return this.nodeType === 3 && this.textContent.trim() === '|';
    }).remove();
    $views.addClass('wpgv-gc-chips');
});
