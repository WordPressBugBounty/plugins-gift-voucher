/* The magnifier on a picture in the admin area: it opens the picture large. */
jQuery(function ($) {
    'use strict';

    function open($button, source, label) {
        var $box = $('<div class="wpgv-mo__lightbox" role="dialog" aria-modal="true"></div>')
            .attr('aria-label', label);
        var $close = $('<button type="button">&times;</button>').attr('aria-label', wpgvZoom.close);
        $box.append($close, $('<img alt="">').attr('src', source));
        function shut() {
            $box.remove();
            $(document).off('keydown.wpgvZoom');
            $button.trigger('focus');
        }
        $box.on('click', shut);
        $(document).on('keydown.wpgvZoom', function (e) {
            if (e.key === 'Escape') {
                shut();
            } else if (e.key === 'Tab') {
                e.preventDefault(); // Close is the only control in the dialog.
            }
        });
        $('body').append($box);
        $close.trigger('focus');
    }

    // The button sits inside the label of a choice: it opens the picture without choosing it.
    $(document).on('click', '.wpgv-mo__zoom', function (event) {
        event.preventDefault();
        var $image = $(this).siblings('img');
        open($(this), $image.attr('src'), $image.attr('alt') || $(this).closest('label').attr('title'));
    });

    wpgvZoom.open = open;
});
