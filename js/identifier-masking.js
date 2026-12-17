/**
 * Identifier Masking: data entry forms, for users with "Hide identifier fields" ticked.
 * The server has already removed the values from the page and ignores these fields on
 * save. This script only makes that visible: each masked field's controls are hidden and
 * disabled, and the mask text (e.g. ---) with a lock is shown in their place.
 * All text is put on the page with jQuery .text(), never as HTML.
 */
var IdentifierMaskingEM = window.IdentifierMaskingEM || {};

(function ($) {
    'use strict';

    /** Everything in a field's row that shows or changes its value. */
    var CONTROLS = 'input:not([type="hidden"]), select, textarea, button, .ui-datepicker-trigger, '
        + '.choicevert, .choicehoriz, .fileuploadlink, .filedownloadlink, .resetLinkParent, .df, '
        + 'a[onclick*="dataHist"], img[onclick*="dataHist"], a[onclick*="dataResPopup"], .sldrparent, .signature-field';

    IdentifierMaskingEM.initForm = function (config) {
        var cfg = config || {};
        var fields = cfg.fields || [];
        if (!fields.length && !cfg.survey) return;
        addStyles();
        var run = function () {
            maskAll(fields, String(cfg.mask || '***'), String(cfg.note || ''));
            if (cfg.survey) surveyWarnings(String(cfg.surveyFlag || ''), String(cfg.openSurveyTitle || ''));
        };
        // REDCap adds date pickers and other buttons in its own ready handlers, so run again later.
        $(run);
        $(window).on('load', run);
        setTimeout(run, 1000);
    };

    function maskAll(fields, mask, note) {
        $.each(fields, function (i, field) {
            var row = $('#' + cssEscape(field) + '-tr');
            if (row.length) maskContainer(row, field, mask);
            // Fields embedded in another field's label ({field}).
            $('.rc-field-embed[var="' + cssEscape(field) + '"]').each(function () { maskContainer($(this), field, mask); });
        });
        if (note && !$('#idm-form-note').length && $('.idm-mask').length) {
            var div = $('<div id="idm-form-note">')
                .append($('<i class="fas fa-user-secret" style="margin-right:6px;"></i>'))
                .append(document.createTextNode(note));
            var table = $('#questiontable');
            if (table.length) table.before(div);
        }
    }

    /**
     * A survey that would show identifier fields: the yellow flag above the form, and
     * "Open survey" and "Log out + Open survey" in Survey options greyed out and doing
     * nothing (REDCap greys out its own choices the same way). Survey Access Code,
     * QR code and Survey Queue stay, which is what the flag is about.
     */
    function surveyWarnings(flag, title) {
        if (flag && !$('#idm-survey-flag').length) {
            var div = $('<div id="idm-survey-flag">')
                .append($('<i class="fas fa-user-secret" style="margin-right:6px;"></i>'))
                .append(document.createTextNode(flag));
            var anchor = $('#idm-form-note').length ? $('#idm-form-note') : $('#questiontable');
            if (anchor.length) anchor.first().before(div);
        }
        // REDCap gives both choices the same id, so match by attribute, not #id
        $('#SurveyActionDropDownUl a[id="surveyoption-openSurvey"]').each(function () {
            var a = $(this);
            if (a.hasClass('idm-survey-off')) return;
            a.addClass('opacity35 idm-survey-off').attr('onclick', '').attr('title', title)
                .css('cursor', 'default').off('click')
                .on('click', function (e) { e.preventDefault(); e.stopImmediatePropagation(); return false; });
        });
    }

    function maskContainer(container, field, mask) {
        var controls = container.find(CONTROLS).not('.idm-mask, .idm-mask *');
        controls.filter('input, select, textarea, button').prop('disabled', true).attr('readonly', 'readonly');
        controls.hide();
        if (container.find('.idm-mask').length) return;
        // Show the mask where the value would be: the data cell, or the row's last cell.
        var cell = container.is('tr') ? container.find('td.data, td.data_matrix').first() : container;
        if (!cell.length) cell = container.children('td').last();
        if (!cell.length) cell = container;
        cell.append($('<span class="idm-mask">')
            .attr('title', 'Identifier field: hidden for your user rights')
            .attr('data-idm-field', field)
            .append($('<i class="fas fa-lock" style="margin-right:5px;font-size:10px;"></i>'))
            .append(document.createTextNode(mask)));
    }

    /** Field names are lower case letters, digits and _, but escape anyway. */
    function cssEscape(s) {
        return (window.CSS && CSS.escape) ? CSS.escape(String(s)) : String(s).replace(/[^a-z0-9_]/gi, '');
    }

    function addStyles() {
        if (document.getElementById('idm-form-styles')) return;
        $('<style id="idm-form-styles">').text(
            '.idm-mask{display:inline-block;min-width:80px;padding:3px 8px;color:#777;background:#eee;' +
            'border:1px solid #d5d5d5;border-radius:3px;font-size:13px;cursor:not-allowed;}' +
            '#idm-form-note{margin:0 0 8px 0;padding:6px 10px;max-width:800px;color:#555;background:#f3f3f3;' +
            'border:1px solid #ddd;border-radius:3px;font-size:12px;}' +
            '#idm-survey-flag{margin:0 0 8px 0;padding:8px 10px;max-width:800px;color:#6b5200;background:#fff7d1;' +
            'border:1px solid #e6cc6a;border-radius:3px;font-size:13px;}'
        ).appendTo('head');
    }
})(jQuery);
