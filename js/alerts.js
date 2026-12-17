/**
 * Identifier Masking: the Alerts & Notifications page.
 *  - A yellow flag at the top of the page reminding alert builders that identifier fields
 *    are hidden from some users or roles, so to take care when piping them.
 *  - Edit alert dialog: when an alert's To, CC, BCC or phone numbers include a user with
 *    "Hide identifier fields" ticked, or its role-based recipients (REDCap 17.6+) include
 *    a masked role, "Prevent piping of data for Identifier fields" is ticked and can't be
 *    unticked, with a note saying why. The server ticks it on save in any case
 *    (IdentifierMasking::forceAlertPiping); this only shows it. A yellow warning under
 *    "Message Attachments" says attachments are sent unchanged (the box doesn't cover them).
 * All text is put on the page with jQuery .text(), never as HTML.
 */
var IdentifierMaskingEM = window.IdentifierMaskingEM || {};

(function ($) {
    'use strict';

    var BOX = 'input[name="prevent-piping-identifiers"]';
    var WATCHED = '#email-to, #email-cc, #email-bcc, #phone-number-to, '
        + 'input[name="email-to-freeform"], input[name="email-cc-freeform"], '
        + 'input[name="email-bcc-freeform"], input[name="phone-number-to-freeform"]';
    /** Role-based recipients (17.6+): one role drop-down per row. */
    var ROLE_SELECTS = '#roles-config-table .role-config-role';

    IdentifierMaskingEM.initAlerts = function (config) {
        var cfg = config || {};
        var recipients = cfg.recipients || {};
        var roles = cfg.roles || {};
        var note = String(cfg.note || '');
        var attachmentNote = String(cfg.attachmentNote || '');
        if ($.isEmptyObject(recipients) && $.isEmptyObject(roles)) return;

        if (cfg.pageFlag) $(function () { pageFlag(String(cfg.pageFlag)); });

        var apply = function () {
            var box = $(BOX);
            if (!box.length) return;
            var who = maskedUsers(typedAddresses(), recipients).concat(maskedRoles(roles));
            $('#idm-alert-note, #idm-attachment-note').remove();
            if (who.length) {
                box.prop('checked', true).addClass('idm-forced');
                $('<div id="idm-alert-note">')
                    .css({ color: '#555', fontWeight: 'normal', fontSize: '11px', marginTop: '4px', clear: 'both' })
                    .append($('<i class="fas fa-lock" style="margin-right:4px;"></i>'))
                    .append(document.createTextNode(note.replace('{users}', who.join(', '))))
                    .appendTo('#prevent-piping-identifiers-box');
                attachmentWarning(attachmentNote.replace('{users}', who.join(', ')));
            } else {
                box.removeClass('idm-forced');
            }
        };
        var applySoon = function () { setTimeout(apply, 50); };

        // Unticking a forced box: stopped before REDCap's own click handler (which asks
        // for confirmation), so the box stays ticked. A click on its label lands here too.
        document.addEventListener('click', function (e) {
            var t = e.target;
            if (t && t.name === 'prevent-piping-identifiers' && $(t).hasClass('idm-forced')) {
                e.preventDefault();
                e.stopImmediatePropagation();
                t.checked = true;
            }
        }, true);

        $(document).on('change input', WATCHED, apply);
        // Role rows are added, changed and removed with REDCap's own buttons
        $(document).on('change', ROLE_SELECTS, apply);
        $(document).on('click', '#roles-config-table-container', applySoon);
        // The dialog is filled with the alert's saved settings as it opens
        $(document).on('shown.bs.modal', function () { apply(); setTimeout(apply, 300); });
        $(apply);
    };

    /**
     * Yellow warning under the "Message Attachments" heading. It sits inside that heading's
     * row, so it's shown and hidden with the section (after "Add attachments", or when the
     * alert already has attachments). If the row isn't there, it goes after the lock note.
     */
    function attachmentWarning(text) {
        if (!text) return;
        var div = $('<div id="idm-attachment-note">')
            .css({ margin: '4px 0 6px 0', padding: '6px 8px', color: '#6b5200', background: '#fff7d1',
                border: '1px solid #e6cc6a', borderRadius: '3px', fontSize: '12px', fontWeight: 'normal' })
            .append($('<i class="fas fa-user-secret" style="margin-right:6px;"></i>'))
            .append(document.createTextNode(text));
        var hdr = $('tr[field="email-attachment-hdr"] > td').first();
        if (hdr.length) hdr.append(div);
        else div.insertAfter('#idm-alert-note');
    }

    /** The reminder at the top of the page, above the Add New Alert button. */
    function pageFlag(text) {
        if ($('#idm-alerts-flag').length) return;
        var anchor = $('button').filter(function () { return /Add New Alert/i.test($(this).text()); }).first();
        if (!anchor.length) return;   // e.g. the Notification Log tab
        var div = $('<div id="idm-alerts-flag">')
            .css({ margin: '0 0 12px 0', padding: '8px 10px', maxWidth: '800px', color: '#6b5200',
                background: '#fff7d1', border: '1px solid #e6cc6a', borderRadius: '3px', fontSize: '13px' })
            .append($('<i class="fas fa-user-secret" style="margin-right:6px;"></i>'))
            .append(document.createTextNode(text));
        // Above the row of buttons
        var row = anchor.parent();
        (row.is('div') ? row : anchor).before(div);
    }

    /** Addresses and numbers chosen or typed in the dialog, as Masker::typedAddresses() reads them. */
    function typedAddresses() {
        var out = [];
        $(WATCHED).each(function () {
            var v = $(this).val();
            if ($.isArray(v)) v = v.join(';');
            String(v || '').replace(/\[[^\]]*\]/g, ' ').split(/[;,\r\n]+/).forEach(function (item) {
                var angle = item.match(/<([^>]+)>/);
                if (angle) item = angle[1];
                item = $.trim(item).replace(/^['"<>]+|['"<>]+$/g, '');
                if (item !== '' && (item.indexOf('@') >= 0 || item.replace(/\D/g, '').length >= 6)) out.push(item);
            });
        });
        return out;
    }

    /** Masked users among the addresses: emails without case, phone numbers by their last 8 digits. */
    function maskedUsers(typed, recipients) {
        var users = [];
        $.each(recipients, function (user, addresses) {
            var hit = typed.some(function (a) {
                return (addresses || []).some(function (k) {
                    k = String(k);
                    if (a.indexOf('@') >= 0) return k.indexOf('@') >= 0 && k.toLowerCase() === a.toLowerCase();
                    var ad = a.replace(/\D/g, ''), kd = k.replace(/\D/g, '');
                    return k.indexOf('@') < 0 && ad.length >= 6 && kd.length >= 6 && ad.slice(-8) === kd.slice(-8);
                });
            });
            if (hit) users.push(user);
        });
        return users;
    }

    /**
     * Role-based recipients that reach a masked user: masked roles, and "All project users"
     * (role_id all_project_users). The server names them (IdentifierMasking::alertRoleLabels).
     */
    function maskedRoles(roles) {
        var out = [];
        $(ROLE_SELECTS).each(function () {
            var id = String($(this).val() || '');
            if (id !== '' && Object.prototype.hasOwnProperty.call(roles, id)) {
                var label = String(roles[id]);
                if (out.indexOf(label) < 0) out.push(label);
            }
        });
        return out;
    }
})(jQuery);
