/**
 * Identifier Masking: User Rights page.
 *  - Adds the "Hide identifier fields" box to the Edit user / Edit role dialog, inside
 *    REDCap's own form, so it's saved with REDCap's Save button. A hidden marker tells
 *    the server the box was on the form (without it, the server leaves masking as it is).
 *  - While the box is ticked: "Full Data Set" export is changed to "Remove all identifier
 *    fields" and can't be picked. The server does the same on save, so this is only so
 *    the dialog shows the truth. (Email Logging stays as set: its pages are masked.)
 *  - Marks masked users and roles in the rights table, and shows the module's warnings.
 * All text is put on the page with jQuery .text(), never as HTML.
 */
var IdentifierMaskingEM = window.IdentifierMaskingEM || {};

(function ($) {
    'use strict';

    var cfg, state;

    IdentifierMaskingEM.initUserRights = function (config) {
        cfg = config || {};
        state = { users: cfg.users || [], roles: cfg.roles || [], warnings: cfg.warnings || [] };
        addStyles();
        $(function () {
            renderTable();
            renderWarnings();
            injectBox();
        });
        // The dialog and the rights table are loaded by AJAX.
        $(document).ajaxComplete(function (event, xhr, settings) {
            var url = String((settings && settings.url) || '');
            if (url.indexOf('UserRights/') === -1) return;
            injectBox();
            renderTable();
            var data = String((settings && settings.data) || '');
            var saved = url.indexOf('UserRights/assign_user.php') !== -1
                || (url.indexOf('UserRights/edit_user.php') !== -1 && data.indexOf('submit-action') !== -1);
            if (saved) refreshState();
        });
        // Keep "Full Data Set" off while the box is ticked, whatever REDCap's own dialog
        // scripts do.
        $(document).on('change', '#user_rights_form input[name="' + cfg.flagName + '"]', function () {
            applyRules($(this).closest('form'), this.checked, true);
        });
        $(document).on('change', '#user_rights_form input[type="radio"][name^="export-form-"]', function () {
            var form = $(this).closest('form');
            if (form.find('input[name="' + cfg.flagName + '"]').prop('checked')) applyRules(form, true, false);
        });
    };

    /** Who the open dialog is for: a role (has a role name) or a user. */
    function dialogTarget(form) {
        var id = String(form.find('input[name="user"]').val() || '');
        var roleName = String(form.find('input[name="role_name"]').val() || '');
        return { isRole: roleName !== '', id: id };
    }

    function isMasked(target) {
        if (target.isRole) return state.roles.indexOf(target.id) !== -1;
        return state.users.indexOf(target.id.toLowerCase()) !== -1;
    }

    /** Add the box after the Email Logging row (or Logging, where Email Logging is off). */
    function injectBox() {
        var form = $('#user_rights_form');
        if (!form.length || form.find('input[name="' + cfg.flagName + '"]').length) return;
        var anchor = form.find('input[name="email_logging"]').closest('tr');
        if (!anchor.length) anchor = form.find('input[name="data_logging"]').closest('tr');
        if (!anchor.length) return;

        var box = $('<input type="checkbox" value="1">').attr('name', cfg.flagName);
        var label = $('<td valign="top">')
            .append($('<i class="fas fa-user-secret" style="margin-right:4px;"></i>'))
            .append($('<span class="idm-rights-label">').text('Hide identifier fields'))
            .append($('<div class="idm-rights-note">').text(
                'Identifier fields show as "' + String(cfg.mask || '***') + '" on forms, reports, Logging, Email Logging and survey pages, and can\'t be edited. '
                + 'Exports are limited to "Remove all identifier fields".'));
        var row = $('<tr id="idm-rights-row">').append(label)
            .append($('<td style="padding-top:2px;" valign="top">').append(box));
        anchor.after(row);

        // The box waits for the saved state (another tab or a new role may have changed it
        // since the page loaded). Until then it's disabled and the "present" marker is left
        // off, so a save in the meantime leaves this user or role's masking unchanged.
        var target = dialogTarget(form);
        box.prop('disabled', true);
        var ready = function () {
            if (!$.contains(document, box[0])) return;
            var on = target.id !== '0' && isMasked(target);
            box.prop('checked', on).prop('disabled', false);
            form.append($('<input type="hidden" value="1">').attr('name', cfg.presentName));
            if (on) applyRules(form, true, false);
        };
        if (target.id === '0') ready(); else refreshState(ready);
    }

    /**
     * Ticked: Full Data Set → Remove all identifier fields, and locked. Unticked (by the
     * user): unlock only what this script locked; values stay.
     */
    function applyRules(form, on, fromBox) {
        var full = form.find('input[type="radio"][name^="export-form-"][value="1"]');
        if (on) {
            full.filter(':checked').each(function () {
                form.find('input[type="radio"][name="' + this.name + '"][value="3"]').prop('checked', true).trigger('change');
            });
            full.not(':disabled').attr('data-idm-locked', '1').prop('disabled', true);
        } else if (fromBox) {
            full.filter('[data-idm-locked]').removeAttr('data-idm-locked').prop('disabled', false);
        }
    }

    /** "Identifiers hidden" after masked roles, and users with their own rights. */
    function renderTable() {
        $('.idm-badge').remove();
        $.each(state.roles, function (i, roleId) {
            $('#rightsTableUserLinkId_' + String(roleId).replace(/[^0-9]/g, '')).after(badge());
        });
        $('a.userLinkInTable').each(function () {
            var link = $(this);
            if (link.attr('inrole') === '1') return;
            if (state.users.indexOf(String(link.attr('userid') || '').toLowerCase()) !== -1) link.after(badge());
        });
    }

    function badge() {
        return $('<span class="idm-badge">')
            .attr('title', 'Hide identifier fields is ticked: identifier values are hidden from this ' + 'user or role.')
            .append($('<i class="fas fa-user-secret"></i>'))
            .append(document.createTextNode(' Identifiers hidden'));
    }

    function renderWarnings() {
        $('#idm-warnings').remove();
        if (!state.warnings.length) return;
        var list = $('<ul>');
        $.each(state.warnings, function (i, text) { list.append($('<li>').text(text)); });
        var div = $('<div id="idm-warnings" class="yellow">')
            .append($('<div style="font-weight:bold;">')
                .append($('<i class="fas fa-exclamation-triangle" style="margin-right:5px;"></i>'))
                .append(document.createTextNode('Identifier Masking')))
            .append(list);
        var where = $('#addUsersRolesDiv');
        if (where.length) where.before(div); else $('#user_rights_roles_table_parent').prepend(div);
    }

    /**
     * Ask the module for the saved lists (a new or copied role's ID is only known there),
     * then call done() if given. If the request fails, done() isn't called.
     */
    function refreshState(done, retried) {
        var module = (cfg.jsmo || '').split('.').reduce(function (o, k) { return o ? o[k] : null; }, window);
        if (!module || typeof module.ajax !== 'function') return;
        var retry = function () {
            // After a role is added, REDCap redirects the next request while it rebuilds its
            // record list cache, so try once more. After that the box stays disabled and the
            // markers stay as they were until the page is reloaded.
            if (!retried) setTimeout(function () { refreshState(done, true); }, 1500);
        };
        module.ajax('get-state', {}).then(function (result) {
            if (!result || !$.isArray(result.users) || !$.isArray(result.roles)) { retry(); return; }
            state = { users: result.users, roles: result.roles, warnings: result.warnings || [] };
            renderTable();
            renderWarnings();
            if (done) done();
        }).catch(retry);
    }

    function addStyles() {
        if (document.getElementById('idm-rights-styles')) return;
        $('<style id="idm-rights-styles">').text(
            '#idm-rights-row .idm-rights-label{font-weight:bold;color:#800000;}' +
            '#idm-rights-row .idm-rights-note{font-size:11px;color:#666;max-width:260px;line-height:1.3;margin:2px 0 0 20px;}' +
            '.idm-badge{display:inline-block;margin-left:6px;padding:0 5px;font-size:11px;line-height:16px;color:#800000;' +
            'background:#f7e8e8;border:1px solid #e3c4c4;border-radius:3px;vertical-align:middle;white-space:nowrap;}' +
            '#idm-warnings{margin:10px 0;max-width:800px;}#idm-warnings ul{margin:5px 0 0 0;padding-left:20px;}'
        ).appendTo('head');
    }
})(jQuery);
