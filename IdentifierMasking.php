<?php
/**
 * REDCap External Module: Identifier Masking
 * Adds a "Hide identifier fields" box to the User Rights dialog for each user and role.
 * For a user with it ticked (directly or through their role), the values of fields marked
 * as Identifiers, and of fields that copy them, are kept out of the pages REDCap sends
 * that user, and shown as "***" (the Mask text setting).
 * @author Kerrin Palazzi, Hunter Medical Research Institute
 *
 * How the parts fit together:
 *  - Storage: two project settings list who is masked: "masked-users" (usernames) and
 *    "masked-roles" (role IDs). A user in a role follows the role's box.
 *  - User Rights page (redcap_user_rights): js/user-rights.js adds the box to the Edit
 *    user / Edit role dialog, inside REDCap's own form, so it's posted with REDCap's save.
 *  - Saving rights (redcap_every_page_before_render on UserRights/edit_user.php): the box
 *    is read and removed from the post, "Full Data Set" export rights are lowered to
 *    "Remove all identifier fields" before REDCap saves them, and the list of masked
 *    users/roles is updated. REDCap's own check that the user may edit rights still applies.
 *    (Email Logging stays as set: its pages are masked like the others.)
 *  - Masked users (redcap_every_page_before_render on every other project page):
 *    their export rights are lowered in memory too (in case they were changed by CSV
 *    upload or the API), pages that would show a masked value are rewritten by an
 *    output buffer before they're sent (Masker.php), endpoints for single masked values
 *    (Data History, field comments, file downloads, Stats & Charts per field) are refused,
 *    and data entry saves have the masked fields removed.
 *  - Data entry forms (redcap_every_page_top): js/identifier-masking.js shows the mask
 *    text in place of each masked field's controls.
 * Administrators are never masked; impersonating a masked user shows the masked view.
 */
namespace HMRI\IdentifierMasking;

use ExternalModules\AbstractExternalModule;

require_once __DIR__.'/Masker.php';

class IdentifierMasking extends AbstractExternalModule {

    const USERS_KEY = 'masked-users';
    const ROLES_KEY = 'masked-roles';
    const MASK_KEY = 'mask-text';

    /** Names of the box and its "box was on the form" marker in the User Rights form. */
    const FORM_FLAG = 'identifier_masking_hide';
    const FORM_PRESENT = 'identifier_masking_present';

    /** REDCap's export right codes (redcap_user_rights.data_export_instruments). */
    const EXPORT_FULL = '1';
    const EXPORT_REMOVE_IDENTIFIERS = '3';

    /** Shown in place of anything refused for a masked user. */
    const REFUSED_TEXT = 'Hidden: this includes identifier fields, which are hidden for your user rights.';

    /** Pages where the masked user's view is rewritten, and how (see maskPage()). */
    const PIPING_PAGES = array('DataEntry/record_status_dashboard.php');
    const LOG_PAGES = array('Logging/index.php', 'Logging/csv_export.php');
    const PARTICIPANT_PAGES = array('Surveys/invite_participants.php', 'Surveys/participant_list.php');
    /** Alerts pages that show sent alerts (Notification Log, its CSV, a record's message). */
    const ALERT_PAGES = array('AlertsController:setup', 'AlertsController:downloadLogs', 'AlertsController:previewAlertMessageByRecord');
    /**
     * Pages listing field comments and data queries (Field Comment Log, Resolve Issues, and
     * their CSVs). REDCap leaves out comments on fields it can't find in the project, so the
     * masked fields are taken out of the in-memory field list for these requests.
     */
    const COMMENT_LIST_PAGES = array(
        'DataQuality/field_comment_log.php', 'DataQuality/field_comment_log_ajax.php', 'DataQuality/field_comment_log_export.php',
        'DataQuality/resolve.php', 'DataQuality/resolve_ajax.php', 'DataQuality/resolve_csv_export.php',
    );
    const REFUSED_PAGES = array(
        'Surveys/participant_export.php', 'Surveys/invitation_log_export.php',
        'Surveys/add_participants.php', 'Surveys/edit_participant.php', 'Surveys/view_sent_email.php',
    );

    /** Users and roles CSV uploads: where the column's values wait between preview and commit. */
    const CSV_PENDING_KEY = 'identifier_masking_csv';

    /** Compose survey invitation: where the user's token secret is kept in the session. */
    const COMPOSE_SESSION_KEY = 'identifier_masking_compose';

    /** Yellow flag on survey-enabled forms that would show a masked value as a survey. */
    const SURVEY_FLAG = 'This survey contains identifier fields. They are hidden here, but anyone who opens it as a survey (Survey Access Code, QR code or Survey Queue) sees them unmasked. Only open it as a survey when needed, and handle what you see according to GCP.';

    /** REDCap's "All project users" choice among an alert's role-based recipients (17.6+). */
    const ALL_USERS_ROLE = 'all_project_users';

    /** Yellow flag on the Alerts & Notifications page when any user or role is masked. */
    const ALERTS_FLAG = 'Identifier fields are hidden from some users or roles in this project. If an alert goes to any of them, "Prevent piping of data for Identifier fields" is selected and locked, and every recipient of that alert gets it without identifier values. Attachments aren\'t covered: they are sent unchanged and may contain identifiers that aren\'t masked (e.g. PDF snapshots).';

    /** @var array|null masked fields for this request */
    private $maskedFieldsCache = null;
    private $knownValuesCache = null;
    private $emailLogKeepCache = null;

    // =====================================================================
    // Hooks
    // =====================================================================

    /**
     * redcap_every_page_before_render
     * Runs before every project page, including AJAX requests (System::initProject).
     * Returns straight away for anyone who isn't masked, except on the two User Rights
     * pages that save rights.
     */
    function redcap_every_page_before_render($project_id) {
        if (empty($project_id) || !defined('PAGE')) return;
        $page = (string) PAGE;
        if ($page === 'UserRights/edit_user.php') { $this->handleRightsSave((int) $project_id); return; }
        if ($page === 'UserRights/assign_user.php') { $this->handleRoleAssignment((int) $project_id); return; }
        if ($page === 'UserRights/import_export_users.php' || $page === 'UserRights/import_export_roles.php') {
            $this->handleRightsCsv((int) $project_id, $page === 'UserRights/import_export_roles.php');
            return;
        }
        // Any user saving an alert: see forceAlertPiping()
        if ($page === 'AlertsController:saveAlert') $this->forceAlertPiping((int) $project_id);
        if (!$this->currentUserMasked()) return;
        $this->lowerRightsInMemory();
        $fields = $this->maskedFields();
        if (empty($fields)) return;
        $this->maskRecordLabels($page, $fields);
        $this->maskPage($page, $fields);
    }

    /**
     * The Custom Record Label and Secondary Unique Field shown next to record IDs (record
     * lists, dashboard, reports, Logging, search, record pages). REDCap builds them from
     * the project's settings, which it copies into global variables for each request
     * (System::initProjectPage). For this request only, those copies are changed:
     *  - piped masked fields in the Custom Record Label become the mask text;
     *  - a masked Secondary Unique Field's value isn't looked up; its label is shown with
     *    the mask text instead, e.g. "(MRN ---)".
     * Nothing is saved. Pages where the settings can be edited or exported are left alone,
     * so a save there can't write the masked label over the real one.
     */
    protected function maskRecordLabels(string $page, array $fields): void {
        foreach (array('ProjectSetup/', 'Design/', 'ProjectGeneral/') as $prefix) {
            if (strpos($page, $prefix) === 0) return;
        }
        $mask = $this->maskText();
        $label = (string) ($GLOBALS['custom_record_label'] ?? '');
        $newLabel = Masker::maskLabelRefs($label, $fields, $mask);

        $secondary = (string) ($GLOBALS['secondary_pk'] ?? '');
        if ($secondary !== '' && !empty($GLOBALS['secondary_pk_display_value']) && in_array($secondary, $fields, true)) {
            $GLOBALS['secondary_pk_display_value'] = 0;
            $secondaryLabel = '';
            if (!empty($GLOBALS['secondary_pk_display_label'])) {
                $meta = $this->getProject()->getREDCapProjectObject()->metadata[$secondary]['element_label'] ?? '';
                // Plain text, with any piping in the field label removed
                $secondaryLabel = trim(preg_replace('/\s+/', ' ', preg_replace('/\[[^\]]*\]/', '', strip_tags(html_entity_decode((string) $meta, ENT_QUOTES)))));
            }
            $plainMask = str_replace(array('[', ']'), array('(', ')'), $mask);
            $newLabel = '('.($secondaryLabel === '' ? '' : $secondaryLabel.' ').$plainMask.')'.($newLabel === '' ? '' : ' '.$newLabel);
        }
        if ($newLabel !== $label) $GLOBALS['custom_record_label'] = $newLabel;

        // Custom event labels and repeating instance labels are kept on REDCap's Project
        // object: the page's $Proj and the copy in Project::$project_cache, from which
        // later "new Project()" calls in this request are filled.
        $pid = (int) $this->getProjectId();
        $projects = array();
        if (isset($GLOBALS['Proj']) && $GLOBALS['Proj'] instanceof \Project) $projects[spl_object_id($GLOBALS['Proj'])] = $GLOBALS['Proj'];
        if (isset(\Project::$project_cache[$pid]) && \Project::$project_cache[$pid] instanceof \Project) {
            $projects[spl_object_id(\Project::$project_cache[$pid])] = \Project::$project_cache[$pid];
        }
        foreach ($projects as $proj) $this->maskProjectLabels($proj, $fields, $mask);
    }

    /** Mask piped masked fields in one Project object's event and repeating instance labels. */
    protected function maskProjectLabels(\Project $proj, array $fields, string $mask): void {
        if (is_array($proj->eventInfo)) {
            foreach ($proj->eventInfo as $eventId => $info) {
                $label = (string) ($info['custom_event_label'] ?? '');
                if ($label !== '') $proj->eventInfo[$eventId]['custom_event_label'] = Masker::maskLabelRefs($label, $fields, $mask);
            }
        }
        // Repeating instance labels are loaded on first use; load them now so they're
        // masked before any page reads them (later calls then return the masked copy).
        if (method_exists($proj, 'setRepeatingFormsEvents')) $proj->setRepeatingFormsEvents();
        if (is_array($proj->RepeatingFormsEvents)) {
            $proj->RepeatingFormsEvents = Masker::maskRepeatLabels($proj->RepeatingFormsEvents, $fields, $mask);
        }
    }

    /**
     * redcap_every_page_top
     * Data entry forms only, for masked users: the script that shows the mask text and,
     * on a survey that would show a masked value, the yellow flag and the greyed-out
     * "Open survey" and "Log out + Open survey" choices.
     */
    function redcap_every_page_top($project_id) {
        if (empty($project_id) || !defined('PAGE')) return;
        if (PAGE === 'AlertsController:setup') { $this->alertsPageScript((int) $project_id); return; }
        if (PAGE !== 'DataEntry/index.php') return;
        if (!isset($_GET['page']) || !$this->currentUserMasked()) return;
        $form = (string) $_GET['page'];
        $proj = $this->getProject()->getREDCapProjectObject();
        $masked = $this->maskedFields();
        $onForm = array();
        foreach ($masked as $field) {
            if (($proj->metadata[$field]['form_name'] ?? '') === $form) $onForm[] = $field;
        }
        $survey = false;
        $surveyId = $proj->forms[$form]['survey_id'] ?? null;
        if (!empty($surveyId) && !empty($masked)) {
            $info = $proj->surveys[$surveyId] ?? array();
            $survey = Masker::formShowsMasked($proj->metadata, $form, $masked, array(
                (string) ($info['instructions'] ?? ''), (string) ($info['acknowledgement'] ?? ''), (string) ($info['title'] ?? ''),
            ));
        }
        if (empty($onForm) && !$survey) return;
        $this->addScript('js/identifier-masking.js', 'IdentifierMaskingEM.initForm', array(
            'fields' => $onForm,
            'mask' => $this->maskText(),
            'note' => 'Identifier fields are hidden for your user rights. They show the mask text and can\'t be edited.',
            'survey' => $survey,
            'surveyFlag' => self::SURVEY_FLAG,
            'openSurveyTitle' => 'Hidden by Identifier Masking: opening the survey would show identifier fields.',
        ));
    }

    /**
     * redcap_user_rights
     * The User Rights page: the box in the Edit user / Edit role dialog, the column in
     * the rights table, and the warnings.
     */
    function redcap_user_rights($project_id) {
        $this->initializeJavascriptModuleObject();
        $config = $this->rightsState((int) $project_id);
        $config['jsmo'] = $this->getJavascriptModuleObjectName();
        $config['flagName'] = self::FORM_FLAG;
        $config['presentName'] = self::FORM_PRESENT;
        $config['mask'] = $this->maskText();
        $this->addScript('js/user-rights.js', 'IdentifierMaskingEM.initUserRights', $config);
    }

    /**
     * redcap_module_ajax: "get-state" refreshes the User Rights page's markers and warnings
     * after REDCap saves a user or role (a new role's ID is only known on the server).
     */
    function redcap_module_ajax($action, $payload, $project_id) {
        if ($action !== 'get-state' || empty($project_id) || !$this->canEditRights()) return null;
        return $this->rightsState((int) $project_id);
    }

    /** Masked users and roles, and the warnings, for the User Rights page. */
    protected function rightsState(int $project_id): array {
        return array(
            'users' => $this->getMaskedUsers(),
            'roles' => $this->getMaskedRoles(),
            'warnings' => $this->userRightsWarnings($project_id),
        );
    }

    /** redcap_module_configuration_settings: fill in the setup checks (display only). */
    function redcap_module_configuration_settings($project_id, $settings) {
        if (empty($project_id) || !is_array($settings)) return $settings;
        foreach ($settings as $i => $setting) {
            if (($setting['key'] ?? '') !== 'setup-checks') continue;
            $settings[$i]['name'] = '<b>Identifier setup checks</b><br>Users and roles are set up on the User Rights page: '
                .'tick "Hide identifier fields" in their Edit user or Edit role dialog.'
                .self::checksHtml($this->setupChecks((int) $project_id));
        }
        return $settings;
    }

    /** validateSettings: the Mask text can't be longer than Masker::MAX_MASK_LENGTH. */
    function validateSettings($settings) {
        return Masker::maskTextError($settings[self::MASK_KEY] ?? null);
    }

    // =====================================================================
    // Saving rights (User Rights page)
    // =====================================================================

    /**
     * Before REDCap's edit_user.php saves a user or role: read the box, lower the rights it
     * implies, and update the masked lists. The box's "present" marker is only on forms the
     * module's script added the box to, so a save from a page without the script (or a
     * script error) leaves the user's masking as it was.
     */
    protected function handleRightsSave(int $project_id): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !isset($_POST['submit-action'])) return;
        if (!$this->canEditRights()) return;   // REDCap refuses the save itself

        $action = (string) $_POST['submit-action'];
        $present = isset($_POST[self::FORM_PRESENT]);
        $hide = $present && !empty($_POST[self::FORM_FLAG]);
        unset($_POST[self::FORM_PRESENT], $_POST[self::FORM_FLAG]);

        // Same test REDCap uses (edit_user.php): a username and no role name means a user.
        $target = trim(strip_tags(html_entity_decode((string) ($_POST['user'] ?? ''), ENT_QUOTES)));
        $isUser = ($target !== '' && (!isset($_POST['role_name']) || $_POST['role_name'] === ''));

        // Deletes: forget the flag only once REDCap has actually removed the user or role.
        if ($action === 'delete_user') {
            register_shutdown_function(function () use ($project_id, $target) {
                if ($this->userRole($project_id, $target) === null) $this->setUserMasked($target, false);
            });
            return;
        }
        if ($action === 'delete_role') {
            register_shutdown_function(function () use ($project_id, $target) {
                $row = $this->query('select count(*) as n from redcap_user_roles where project_id = ? and role_id = ?', array($project_id, $target))->fetch_assoc();
                if ($row !== null && (int) $row['n'] === 0) $this->setRoleMasked($target, false);
            });
            return;
        }
        if ($action === 'copy_role') {
            // The copy keeps the source role's box. Its ID only exists once REDCap has saved it.
            $source = $target;
            $newName = html_entity_decode((string) ($_POST['role_name_edit'] ?? ''), ENT_QUOTES);
            if (in_array($source, $this->getMaskedRoles(), true) && $newName !== '') {
                register_shutdown_function(function () use ($project_id, $newName) {
                    $this->maskNewestRoleNamed($project_id, $newName);
                });
            }
            return;
        }
        if (!$present) return;

        if ($hide) self::lowerPostedRights($_POST);

        if ($isUser) {
            $this->setUserMasked($target, $hide);
        } elseif ($target === '0') {
            // New role: REDCap creates it in this request, so finish once it's saved.
            $name = strip_tags(html_entity_decode((string) ($_POST['role_name'] ?? ''), ENT_QUOTES));
            if ($hide && $name !== '') {
                register_shutdown_function(function () use ($project_id, $name) {
                    $this->maskNewestRoleNamed($project_id, $name);
                });
            }
        } else {
            $this->setRoleMasked($target, $hide);
        }
    }

    /** In a User Rights save: Full Data Set exports become Remove all identifier fields. */
    public static function lowerPostedRights(array &$post): void {
        foreach ($post as $key => $value) {
            if (strpos((string) $key, 'export-form-') === 0 && (string) $value === self::EXPORT_FULL) {
                $post[$key] = self::EXPORT_REMOVE_IDENTIFIERS;
            }
        }
    }

    /**
     * UserRights/assign_user.php: a user taken out of a role keeps the role's rights as
     * their own (REDCap copies them), so they keep the role's box too. A user put into a
     * role follows the role from then on.
     */
    protected function handleRoleAssignment(int $project_id): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !$this->canEditRights()) return;
        $user = (string) ($_POST['username'] ?? '');
        if ($user === '') return;
        // REDCap can refuse the change (e.g. Data Access Group or access control checks), so
        // compare the user's role before and after the request, once REDCap has finished.
        $before = $this->userRole($project_id, $user);
        register_shutdown_function(function () use ($project_id, $user, $before) {
            $after = $this->userRole($project_id, $user);
            if ($after === $before || $after === null) return;   // unchanged, or user removed
            if ($after === '') {
                // Taken out of a role: they keep the role's rights, and its box.
                if ($before !== '' && in_array($before, $this->getMaskedRoles(), true)) $this->setUserMasked($user, true);
            } else {
                // Put in a role: the role's box applies from now on.
                $this->setUserMasked($user, false);
            }
        });
    }

    // =====================================================================
    // Users and roles CSV files (User Rights: Upload or download users, roles, and assignments)
    // =====================================================================

    /**
     * Users and roles CSV files: downloads get a hide_identifier_fields column (1/0); in
     * uploads the module reads it, takes it out before REDCap reads the file, and applies
     * it once REDCap has committed the upload. Blank cells, or no column, change nothing.
     *  - Users file: only for users without a role (a role's box decides for its users); a
     *    value that differs from the user's role is an error. Downloads show what applies
     *    to each user (their role's box if they're in one).
     *  - Roles file: by unique_role_name, so new roles (no unique name yet) can't be set in
     *    the same upload.
     * Rows that will be masked have Full Data Set export lowered to "Remove all identifier
     * fields", as in the dialog, so REDCap's preview shows it.
     * Upload is in two steps (import_export_*.php in 17.5.0): the file is previewed, then
     * REDCap posts the previewed content back to commit. The column is taken out at the
     * preview, so its values wait in the session until the commit.
     */
    protected function handleRightsCsv(int $project_id, bool $roles): void {
        if (!$this->canEditRights()) return;   // REDCap refuses the page itself
        $keyColumn = $roles ? 'unique_role_name' : 'username';
        $type = $roles ? 'userroles' : 'users';
        $delimiter = (string) \User::getCsvDelimiter();
        $action = (string) ($_GET['action'] ?? '');

        if ($action === 'download') {
            $masked = $roles ? $this->maskedRoleNames($project_id) : $this->maskedUsernames($project_id);
            $this->startFilter(function ($out) use ($keyColumn, $masked, $delimiter) {
                return Masker::addRightsCsvColumn($out, $keyColumn, $masked, $delimiter);
            });
            return;
        }
        // Help, and the role assignments file, aren't changed
        if ($action !== '' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;

        $file = $_FILES['file']['tmp_name'] ?? '';
        $preview = is_string($file) && $file !== '' && is_uploaded_file($file);
        $csv = $preview ? (string) file_get_contents($file) : (string) ($_POST['csv_content'] ?? '');
        if ($csv === '') return;

        $current = $roles ? $this->maskedRoleNames($project_id) : $this->maskedUsernames($project_id);
        $result = Masker::takeRightsCsvColumn($csv, $keyColumn, $current, $delimiter);
        $hasColumn = $result['csv'] !== $csv || !empty($result['values']) || !empty($result['errors']);
        $errors = $result['errors'];
        if (!$roles) $errors = array_merge($errors, $this->roleConflicts($project_id, $result['values']));
        if (!empty($errors)) { $this->refuseRightsCsv($project_id, $type, $errors); return; }

        if ($preview) {
            if ($hasColumn) {
                file_put_contents($file, $result['csv']);
                $_SESSION[self::CSV_PENDING_KEY][$project_id][$type] = $result['values'];
            } else {
                unset($_SESSION[self::CSV_PENDING_KEY][$project_id][$type]);
            }
            return;
        }

        // Commit
        if ($hasColumn) {
            $_POST['csv_content'] = $result['csv'];
            $values = $result['values'];
        } else {
            $values = $_SESSION[self::CSV_PENDING_KEY][$project_id][$type] ?? array();
        }
        unset($_SESSION[self::CSV_PENDING_KEY][$project_id][$type]);
        if (empty($values) || !is_array($values)) return;
        // Applied once REDCap has finished, only if it committed the upload
        register_shutdown_function(function () use ($project_id, $roles, $type, $values) {
            if (($_SESSION['imported'] ?? '') !== $type || !empty($_SESSION['errors'])) return;
            $this->applyRightsCsv($project_id, $roles, $values);
        });
    }

    /** Usernames (lower case) whose masking applies to them: their role's box, or their own. */
    protected function maskedUsernames(int $project_id): array {
        $users = $this->getMaskedUsers();
        $roles = $this->getMaskedRoles();
        $out = array();
        $q = $this->query('select username, role_id from redcap_user_rights where project_id = ?', array($project_id));
        while ($row = $q->fetch_assoc()) {
            $user = strtolower((string) $row['username']);
            $masked = $row['role_id'] !== null ? in_array((string) $row['role_id'], $roles, true) : in_array($user, $users, true);
            if ($masked) $out[] = $user;
        }
        return $out;
    }

    /** Unique role names of the masked roles. */
    protected function maskedRoleNames(int $project_id): array {
        $roles = $this->getMaskedRoles();
        $out = array();
        $q = $this->query('select role_id, unique_role_name from redcap_user_roles where project_id = ?', array($project_id));
        while ($row = $q->fetch_assoc()) {
            if (in_array((string) $row['role_id'], $roles, true) && (string) $row['unique_role_name'] !== '') $out[] = (string) $row['unique_role_name'];
        }
        return $out;
    }

    /** Users file: errors for users in a role whose value differs from the role's box. */
    protected function roleConflicts(int $project_id, array $values): array {
        if (empty($values)) return array();
        $maskedRoles = $this->getMaskedRoles();
        $errors = array();
        $q = $this->query('select r.username, r.role_id, o.role_name from redcap_user_rights r
            join redcap_user_roles o on o.role_id = r.role_id where r.project_id = ?', array($project_id));
        while ($row = $q->fetch_assoc()) {
            $user = strtolower((string) $row['username']);
            if (!array_key_exists($user, $values)) continue;
            if ($values[$user] !== in_array((string) $row['role_id'], $maskedRoles, true)) {
                $errors[] = Masker::RIGHTS_CSV_COLUMN.' for "'.$row['username'].'": they\'re in the role "'.$row['role_name']
                    .'", which decides whether identifier fields are hidden for them. Change it on the role (Edit role dialog or the roles file), or leave it blank here.';
            }
        }
        return $errors;
    }

    /** Stop an upload with errors, shown the way REDCap shows its own upload errors. */
    protected function refuseRightsCsv(int $project_id, string $type, array $errors): void {
        unset($_SESSION[self::CSV_PENDING_KEY][$project_id][$type]);
        $_SESSION['imported'] = $type;
        $_SESSION['count'] = 0;
        $_SESSION['errors'] = $errors;
        $_SESSION['csv_content'] = '';
        $_SESSION['preview'] = '';
        header('Location: '.APP_PATH_WEBROOT.'UserRights/index.php?pid='.$project_id);
        $this->stop();
    }

    /** After a committed upload: set the boxes. Users in a role are skipped (the role decides). */
    protected function applyRightsCsv(int $project_id, bool $roles, array $values): void {
        if ($roles) {
            $q = $this->query('select role_id, unique_role_name from redcap_user_roles where project_id = ?', array($project_id));
            while ($row = $q->fetch_assoc()) {
                $name = (string) $row['unique_role_name'];
                if ($name !== '' && array_key_exists($name, $values)) $this->setRoleMasked((string) $row['role_id'], (bool) $values[$name]);
            }
            return;
        }
        foreach ($values as $user => $masked) {
            if ($this->userRole($project_id, (string) $user) === '') $this->setUserMasked((string) $user, (bool) $masked);
        }
    }

    /** The user's role ID ('' if none), or null if they aren't in the project. */
    protected function userRole(int $project_id, string $user): ?string {
        $row = $this->query('select role_id from redcap_user_rights where project_id = ? and username = ?', array($project_id, $user))->fetch_assoc();
        if ($row === null) return null;
        return $row['role_id'] === null ? '' : (string) $row['role_id'];
    }

    /** Mask the role just created or copied (the newest one with this name). */
    protected function maskNewestRoleNamed(int $project_id, string $name): void {
        $row = $this->query('select max(role_id) as role_id from redcap_user_roles where project_id = ? and role_name = ?', array($project_id, $name))->fetch_assoc();
        if ($row !== null && $row['role_id'] !== null) $this->setRoleMasked((string) $row['role_id'], true);
    }

    /** The current user may edit user rights in this project (or is an admin). */
    protected function canEditRights(): bool {
        if ($this->isSuperUser()) return true;
        global $user_rights;
        return is_array($user_rights) && (string) ($user_rights['user_rights'] ?? '0') === '1';
    }

    // =====================================================================
    // Who is masked
    // =====================================================================

    /** @return string[] usernames (lower case) with the box ticked as their own rights */
    public function getMaskedUsers(): array {
        return self::cleanList($this->getProjectSetting(self::USERS_KEY), true);
    }

    /** @return string[] role IDs with the box ticked */
    public function getMaskedRoles(): array {
        return self::cleanList($this->getProjectSetting(self::ROLES_KEY), false);
    }

    public static function cleanList($value, bool $lower): array {
        if (!is_array($value)) return array();
        $out = array();
        foreach ($value as $v) {
            if (!is_scalar($v) || trim((string) $v) === '') continue;
            $v = trim((string) $v);
            $out[$lower ? strtolower($v) : $v] = true;
        }
        // Array keys like "17" become integers in PHP, so turn them back into strings.
        return array_map('strval', array_keys($out));
    }

    protected function setUserMasked(string $user, bool $masked): void {
        $user = strtolower(trim($user));
        if ($user === '') return;
        $list = array_values(array_diff($this->getMaskedUsers(), array($user)));
        if ($masked) $list[] = $user;
        $this->saveList(self::USERS_KEY, $list);
    }

    protected function setRoleMasked(string $roleId, bool $masked): void {
        if (!ctype_digit($roleId)) return;
        $list = array_values(array_diff($this->getMaskedRoles(), array($roleId)));
        if ($masked) $list[] = $roleId;
        $this->saveList(self::ROLES_KEY, $list);
    }

    /**
     * Save a masked list. The callers have checked the user may edit rights, which isn't
     * the framework's "configure this module" permission, so that check is turned off.
     */
    protected function saveList(string $key, array $list): void {
        $this->disableUserBasedSettingPermissions();
        $this->setProjectSetting($key, array_values($list));
    }

    /**
     * Whether the current user is masked in this project: never for administrators (unless
     * impersonating a user), otherwise their role's box, or their own if not in a role.
     */
    protected function currentUserMasked(): bool {
        if ($this->isSuperUser()) return false;
        global $user_rights;
        if (!is_array($user_rights) || empty($user_rights['username'])) return false;
        $role = (string) ($user_rights['role_id'] ?? '');
        if ($role !== '') return in_array($role, $this->getMaskedRoles(), true);
        return in_array(strtolower((string) $user_rights['username']), $this->getMaskedUsers(), true);
    }

    /**
     * For this request only: export rights no higher than Remove all identifier fields,
     * whatever is stored (rights can also be set by CSV upload or the API, which bypass the
     * dialog). Covers exports, reports' export buttons and PDFs made in the browser; API
     * requests don't run this hook (the User Rights page warns instead).
     */
    protected function lowerRightsInMemory(): void {
        global $user_rights;
        if (!is_array($user_rights)) return;
        if (isset($user_rights['forms_export']) && is_array($user_rights['forms_export'])) {
            foreach ($user_rights['forms_export'] as $form => $right) {
                if ((string) $right === self::EXPORT_FULL) $user_rights['forms_export'][$form] = self::EXPORT_REMOVE_IDENTIFIERS;
            }
        }
        $GLOBALS['user_rights'] = $user_rights;
    }

    /** Identifier fields plus the fields that copy them (Masker::derivedFields). */
    protected function maskedFields(): array {
        if ($this->maskedFieldsCache !== null) return $this->maskedFieldsCache;
        $proj = $this->getProject()->getREDCapProjectObject();
        $ids = Masker::identifierFields($proj->metadata, (string) $proj->table_pk);
        $this->maskedFieldsCache = array_values(array_merge($ids, Masker::derivedFields($proj->metadata, $ids)));
        return $this->maskedFieldsCache;
    }

    protected function maskText(): string {
        return Masker::maskText($this->getProjectSetting(self::MASK_KEY));
    }

    // =====================================================================
    // Masking pages
    // =====================================================================

    /** Refuse, rewrite or leave the page, for a masked user. */
    protected function maskPage(string $page, array $fields): void {
        $mask = $this->maskText();

        if (in_array($page, self::REFUSED_PAGES, true)) { $this->refuse(); return; }

        switch ($page) {
            case 'DataEntry/index.php':
            case 'DataEntry/record_home.php':
                if ($page === 'DataEntry/index.php' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') Masker::stripPost($_POST, $fields);
                $record = isset($_GET['id']) ? (string) $_GET['id'] : '';
                $this->startFilter(function ($out) use ($fields, $mask, $record) {
                    $out = Masker::maskPiping(Masker::maskFormHtml($out, $fields, $mask), $fields, $mask);
                    // Values piped by the server (e.g. into a label from another form) have no
                    // marker around them, so this record's values are also looked for in the text.
                    return Masker::maskKnownValues($out, $this->recordValues($record, $fields), $mask, true);
                });
                return;
            case 'DataEntry/data_history_popup.php':
                if (in_array((string) ($_POST['field_name'] ?? ''), $fields, true)) $this->refuse();
                return;
            case 'DataQuality/data_resolution_popup.php':
                // Field comments / data queries: viewing and adding, on a masked field (or a
                // custom rule REDCap treats as that field)
                if ($this->commentFieldMasked($fields)) $this->refuseComments();
                return;
            case 'DataQuality/field_comment_log_edit_delete_ajax.php':
                if (in_array((string) $this->commentField((int) ($_POST['res_id'] ?? 0)), $fields, true)) $this->refuseComments();
                return;
            case 'DataQuality/data_resolution_file_download.php':
                if (in_array((string) $this->commentField((int) ($_GET['res_id'] ?? 0)), $fields, true)) $this->refuse();
                return;
            case 'DataEntry/file_download.php':
            case 'DataEntry/file_delete.php':
                if (in_array((string) ($_GET['field_name'] ?? ''), $fields, true)) $this->refuse();
                return;
            case 'DataEntry/file_upload.php':
                if (in_array((string) ($_POST['field_name'] ?? ''), $fields, true)) $this->refuse();
                return;
            case 'DataEntry/search.php':
                if (in_array((string) ($_GET['field'] ?? ''), $fields, true)) { echo '[]'; $this->stop(); return; }
                $this->startFilter(function ($out) use ($fields) { return $this->filterSearch($out, $fields); });
                return;
            case 'DataExport/report_ajax.php':
                $this->startFilter(function ($out) use ($fields, $mask) { return Masker::maskReportHtml($out, $fields, $mask); });
                return;
            case 'DataExport/stats_highlowmiss.php':
                if (in_array((string) ($_POST['field'] ?? ''), $fields, true)) $this->refuse();
                return;
            case 'DataExport/plot_chart.php':
                $this->removePlotFields($fields);
                return;
            case 'EmailLoggingController:index':
                // The old (pre-v13) email log is a CSV file the module can't mask
                if (isset($_GET['legacy']) && (isset($_GET['fetchheaders']) || isset($_GET['fetchdata']) || isset($_GET['download_all']))) $this->refuse();
                return;
            case 'EmailLoggingController:search':
                $terms = Masker::emailSearchTerms((string) ($_POST['term'] ?? ''));
                $target = (string) ($_POST['target'] ?? '');
                $this->startFilter(function ($out) use ($fields, $mask, $terms, $target) {
                    return $this->maskEmailSearch($out, $fields, $mask, $terms, $target);
                });
                return;
            case 'EmailLoggingController:view':
                $this->startFilter(function ($out) use ($fields, $mask) {
                    return Masker::maskEmailView($out, $this->knownValues($fields), $this->emailLogKeep(), $mask);
                });
                return;
            case 'Surveys/invite_participant_popup.php':
                $this->maskCompose($fields, $mask);
                return;
            case 'Surveys/survey_invitation_ajax.php':
                // The delete and change-time dialogs for a scheduled invitation name the
                // participant's email. The reply is JSON, so the plain mask text is used.
                $this->startFilter(function ($out) use ($fields, $mask) {
                    return Masker::maskKnownText($out, $this->participantValues($fields), $mask);
                });
                return;
            case 'DataExport/index.php':
                if (isset($_GET['stats_charts'])) {
                    $this->startFilter(function ($out) use ($fields, $mask) { return Masker::maskStatsHtml($out, $fields, $mask); });
                }
                return;
        }

        if (in_array($page, self::COMMENT_LIST_PAGES, true)) {
            $this->hideFieldsFromProject($fields);
        } elseif (in_array($page, self::PIPING_PAGES, true)) {
            $this->startFilter(function ($out) use ($fields, $mask) { return Masker::maskPiping($out, $fields, $mask); });
        } elseif (in_array($page, self::LOG_PAGES, true)) {
            $lang = $GLOBALS['lang'] ?? array();
            $fieldLabel = (string) ($lang['reporting_49'] ?? 'Field:');
            $commentLabel = (string) ($lang['dataqueries_195'] ?? 'Comment').(string) ($lang['colon'] ?? ':');
            $this->startFilter(function ($out) use ($fields, $mask, $fieldLabel, $commentLabel) {
                $out = Masker::maskLogText($out, $fields, $mask);
                // Field comments and data queries on masked fields
                $out = Masker::maskCommentLog($out, $fields, $mask, $fieldLabel, $commentLabel);
                // Sent alerts, confirmation emails and SMS invitations: recipients and piped
                // values (only looked up if the page has any)
                $found = false;
                foreach (Masker::SENT_MESSAGE_MARKERS as $marker) $found = $found || strpos($out, $marker) !== false;
                if (!$found) return $out;
                return Masker::maskSentMessages($out, $this->knownValues($fields), $this->typedAlertAddresses(), $mask);
            });
        } elseif (in_array($page, self::ALERT_PAGES, true)) {
            // Notification Log, its CSV and the message of a sent alert: values piped into
            // subjects and messages, as well as recipients' addresses
            $plain = $page === 'AlertsController:downloadLogs';
            $this->startFilter(function ($out) use ($fields, $mask, $plain) {
                $values = $this->knownValues($fields);
                return $plain ? Masker::maskKnownText($out, $values, $mask) : Masker::maskKnownValues($out, $values, $mask);
            });
        } elseif (in_array($page, self::PARTICIPANT_PAGES, true) || strpos($page, 'AlertsController') === 0) {
            $this->startFilter(function ($out) use ($fields, $mask) {
                return Masker::maskKnownValues($out, $this->participantValues($fields), $mask);
            });
        }
    }

    /**
     * Run $filter over everything the page prints. The buffer's callback runs when the page
     * ends (including on exit), so the masked values never leave the server.
     *
     * The framework runs each hook inside its own output buffer and closes the top buffer
     * when the hook returns (ExternalModules::callHook: ob_start() ... echo ob_get_clean()).
     * So a second, plain buffer goes on top of the filter for the framework to close; the
     * filter stays open until the page ends. (If a framework version stops doing this, the
     * plain buffer is simply flushed into the filter at the end.)
     */
    protected function startFilter(callable $filter): void {
        // The page is filtered as a whole (a value could be split across chunks): output
        // flushed early is held back here until the end. Output REDCap cleans away is dropped.
        $held = '';
        ob_start(function ($buffer, $phase) use ($filter, &$held) {
            if ($phase & PHP_OUTPUT_HANDLER_CLEAN) { $held = ''; return ''; }
            $held .= (string) $buffer;
            if (!($phase & PHP_OUTPUT_HANDLER_FINAL)) return '';
            $out = $filter($held);
            $held = '';
            return is_string($out) ? $out : '';
        });
        ob_start();
    }

    /**
     * Compose survey invitation dialog (Survey options on a form). Its To lists offer the
     * participant's email addresses and phone numbers. Each is swapped for a token (a keyed
     * hash with a secret kept in the user's REDCap session), and swapped back here when the
     * invitation is sent, so the invitation still goes to the real address. Without a
     * session, the addresses are left out of the lists instead (the user can still type one).
     * The page filter runs after the session has closed, so nothing is saved there.
     */
    protected function maskCompose(array $fields, string $mask): void {
        $action = (string) ($_POST['action'] ?? '');
        $secret = $this->composeSecret($action === 'popup');
        if ($action === 'popup') {
            $newToken = $secret === null
                ? function ($value) { return ''; }
                : function ($value) use ($secret) { return Masker::composeToken((string) $value, $secret); };
            $this->startFilter(function ($out) use ($fields, $mask, $newToken) {
                $map = array();
                $masked = Masker::maskComposeRecipients($out, $mask, $newToken, $map);
                // Anywhere else in the dialog
                return Masker::maskKnownValues($masked, $this->participantValues($fields), $mask);
            });
            return;
        }
        if ($action === 'email') {
            $record = (string) ($_POST['record'] ?? '');
            $map = $secret === null ? array() : Masker::composeTokenMap($this->composeAddresses($record), $secret);
            $used = Masker::resolveComposeTokens($_POST, $map);
            // The reply names the recipient ("... scheduled for a@b.org")
            $this->startFilter(function ($out) use ($fields, $mask, $used) {
                $values = $this->participantValues($fields);
                foreach ($used as $v) $values = array_merge($values, array($v), self::phoneDisplays($v));
                return Masker::maskKnownValues($out, $values, $mask);
            });
        }
    }

    /** The user's secret for Compose tokens, made when first needed; null without a session. */
    protected function composeSecret(bool $create): ?string {
        if (session_status() !== PHP_SESSION_ACTIVE) return null;
        $s = $_SESSION[self::COMPOSE_SESSION_KEY] ?? null;
        if (is_string($s) && strlen($s) === 64) return $s;
        if (!$create) return null;
        return $_SESSION[self::COMPOSE_SESSION_KEY] = bin2hex(random_bytes(32));
    }

    /**
     * Every address the Compose dialog can offer for a record (Surveys/invite_participant_popup.php
     * in 17.5.0): Participant List emails and phones, values of the survey email and phone
     * fields, and addresses entered earlier. More than REDCap offers is fine: a token only
     * matches the address it was made from.
     */
    protected function composeAddresses(string $record): array {
        if ($record === '') return array();
        $pid = $this->getProjectId();
        $out = array();
        $q = $this->query('select p.participant_email, p.participant_phone, e.static_email, e.static_phone
            from redcap_surveys_participants p
            join redcap_surveys s on s.survey_id = p.survey_id
            join redcap_surveys_response r on r.participant_id = p.participant_id
            left join redcap_surveys_emails_recipients e on e.participant_id = p.participant_id
            where s.project_id = ? and r.record = ?', array($pid, $record));
        while ($row = $q->fetch_assoc()) {
            foreach ($row as $v) if ($v !== null && $v !== '') $out[] = (string) $v;
        }
        $proj = $this->getProject()->getREDCapProjectObject();
        $fieldNames = array((string) ($GLOBALS['survey_email_participant_field'] ?? ''), (string) ($GLOBALS['survey_phone_participant_field'] ?? ''));
        foreach ((array) $proj->surveys as $info) $fieldNames[] = (string) ($info['email_participant_field'] ?? '');
        $fieldNames = array_values(array_filter(array_unique($fieldNames), function ($f) use ($proj) { return $f !== '' && isset($proj->metadata[$f]); }));
        if (!empty($fieldNames)) {
            $data = \REDCap::getData(array('project_id' => $pid, 'return_format' => 'json-array', 'records' => array($record), 'fields' => $fieldNames));
            foreach ((array) $data as $row) {
                foreach ($fieldNames as $f) {
                    if (!isset($row[$f]) || $row[$f] === '') continue;
                    $out[] = (string) $row[$f];
                    // REDCap offers phone numbers as digits only
                    $digits = preg_replace('/\D/', '', (string) $row[$f]);
                    if (strpos((string) $row[$f], '@') === false && $digits !== '') $out[] = $digits;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** Send a short notice instead of the page (AJAX requests show it in their popup). */
    protected function refuse(): void {
        echo htmlspecialchars(self::REFUSED_TEXT, ENT_QUOTES);
        $this->stop();
    }

    protected function stop(): void {
        $this->exitAfterHook();
    }

    /**
     * The comment popup expects JSON (content + title) when it opens, so it gets the refused
     * text in a dialog; a save gets plain text, which REDCap treats as a failure.
     */
    protected function refuseComments(): void {
        if (($_POST['action'] ?? '') === 'view' || (PAGE === 'DataQuality/field_comment_log_edit_delete_ajax.php')) {
            header('Content-Type: application/json');
            echo json_encode(array(
                'content' => htmlspecialchars(self::REFUSED_TEXT, ENT_QUOTES), 'html' => htmlspecialchars(self::REFUSED_TEXT, ENT_QUOTES),
                'title' => 'Comments', 'actionButton' => '', 'closeButton' => 'Close',
            ));
            $this->stop();
            return;
        }
        $this->refuse();
    }

    /**
     * Whether a field comment / data query request is about a masked field: its field_name,
     * or a custom data quality rule whose logic has one field (REDCap files those under
     * the field, DataQuality::ruleContainsOneField).
     */
    protected function commentFieldMasked(array $fields): bool {
        $field = (string) ($_POST['field_name'] ?? '');
        if ($field !== '') return in_array($field, $fields, true);
        $rule = (string) ($_POST['rule_id'] ?? '');
        if ($rule === '' || !ctype_digit($rule) || !class_exists('\DataQuality')) return false;
        $one = (new \DataQuality())->ruleContainsOneField($rule);
        return is_string($one) && in_array($one, $fields, true);
    }

    /** The field a field comment / data query response (res_id) belongs to, or null. */
    protected function commentField(int $resId): ?string {
        if ($resId <= 0) return null;
        $q = $this->query(
            'select s.field_name from redcap_data_quality_resolutions r
             join redcap_data_quality_status s on s.status_id = r.status_id
             where r.res_id = ? and s.project_id = ?',
            array($resId, (int) $this->getProjectId())
        );
        $row = $q ? $q->fetch_assoc() : null;
        return ($row && $row['field_name'] !== null) ? (string) $row['field_name'] : null;
    }

    /**
     * For this request only, take the masked fields out of REDCap's in-memory list of the
     * project's fields, so pages that skip comments on unknown fields (Field Comment Log,
     * Resolve Issues and their CSVs) leave them out. Nothing is saved.
     */
    protected function hideFieldsFromProject(array $fields): void {
        $pid = (int) $this->getProjectId();
        $projects = array();
        if (isset($GLOBALS['Proj']) && $GLOBALS['Proj'] instanceof \Project) $projects[spl_object_id($GLOBALS['Proj'])] = $GLOBALS['Proj'];
        if (isset(\Project::$project_cache[$pid]) && \Project::$project_cache[$pid] instanceof \Project) {
            $projects[spl_object_id(\Project::$project_cache[$pid])] = \Project::$project_cache[$pid];
        }
        foreach ($projects as $proj) {
            if (!is_array($proj->metadata)) continue;
            foreach ($fields as $field) unset($proj->metadata[$field]);
        }
    }

    /**
     * Record search results: drop results whose matched text is a masked value of that
     * record (REDCap searches every field, and its results show the value found).
     */
    protected function filterSearch(string $out, array $fields): string {
        $results = json_decode($out, true);
        if (!is_array($results) || empty($results)) return $out;
        $records = array();
        foreach ($results as $r) $records[Masker::searchResultRecord((string) ($r['value'] ?? ''))] = true;
        $values = $this->maskedValuesByRecord(array_map('strval', array_keys($records)), $fields);
        $kept = array();
        foreach ($results as $r) {
            $record = Masker::searchResultRecord((string) ($r['value'] ?? ''));
            if (Masker::keepSearchResult(Masker::searchResultText((string) ($r['label'] ?? '')), $record, $values)) $kept[] = $r;
        }
        $json = json_encode($kept);
        return $json === false ? '[]' : $json;
    }

    /**
     * One record's values of the masked text fields (text, notes, calculated), as they may
     * appear on the page. Coded fields are left out: their labels (e.g. "Female") are
     * also the choices shown on the form.
     */
    protected function recordValues(string $record, array $fields): array {
        if ($record === '') return array();
        $proj = $this->getProject()->getREDCapProjectObject();
        $textFields = array();
        foreach ($fields as $f) {
            if (in_array($proj->metadata[$f]['element_type'] ?? '', array('text', 'textarea', 'calc'), true)) $textFields[] = $f;
        }
        $values = array();
        foreach ($this->maskedValuesByRecord(array($record), $textFields)[$record] ?? array() as $v) {
            foreach (Masker::displayVariants($v) as $variant) $values[] = $variant;
        }
        return array_values(array_unique($values));
    }

    /** record => masked field values (every event and instance) for the given records. */
    protected function maskedValuesByRecord(array $records, array $fields): array {
        if (empty($records)) return array();
        $data = \REDCap::getData(array(
            'project_id' => $this->getProjectId(), 'return_format' => 'json-array',
            'records' => $records, 'fields' => array_merge(array($this->getRecordIdField()), $fields),
        ));
        $pk = $this->getRecordIdField();
        $out = array();
        foreach ((array) $data as $row) {
            $record = (string) ($row[$pk] ?? '');
            foreach ($row as $key => $value) {
                if ($key === $pk || $value === '' || $value === null) continue;
                $base = preg_replace('/___.+$/', '', (string) $key);
                if (in_array($base, $fields, true)) $out[$record][] = (string) $value;
            }
        }
        return $out;
    }

    /**
     * Values to mask on the survey distribution and alert pages: every participant email,
     * phone number and Participant Identifier, and the values of masked fields validated
     * as email or phone (the designated email field and any other recipient field). Other
     * values (e.g. names) aren't searched for: a short name such as "May" would also hide
     * ordinary words on the page.
     */
    protected function participantValues(array $fields): array {
        $pid = $this->getProjectId();
        $values = array();
        $q = $this->query('select p.participant_email, p.participant_phone, p.participant_identifier
            from redcap_surveys_participants p join redcap_surveys s on s.survey_id = p.survey_id
            where s.project_id = ?', array($pid));
        while ($row = $q->fetch_assoc()) {
            foreach ($row as $key => $v) {
                if ($v === null || $v === '') continue;
                $values[] = (string) $v;
                if ($key === 'participant_phone') $values = array_merge($values, self::phoneDisplays((string) $v));
            }
        }
        $proj = $this->getProject()->getREDCapProjectObject();
        $textFields = array();
        foreach ($fields as $f) {
            $validation = (string) ($proj->metadata[$f]['element_validation_type'] ?? '');
            if (($proj->metadata[$f]['element_type'] ?? '') === 'text' && preg_match('/^(email|phone)/', $validation)) $textFields[] = $f;
        }
        if (!empty($textFields)) {
            $data = \REDCap::getData(array('project_id' => $pid, 'return_format' => 'json-array', 'fields' => $textFields));
            foreach ((array) $data as $row) {
                foreach ($textFields as $f) {
                    if (!isset($row[$f]) || $row[$f] === '') continue;
                    $values[] = (string) $row[$f];
                    if (strpos((string) $row[$f], '@') === false) $values = array_merge($values, self::phoneDisplays((string) $row[$f]));
                }
            }
        }
        return array_values(array_unique($values));
    }

    /**
     * A phone number as REDCap displays it: formatPhone() on the Survey Invitation Log and
     * Participant List (e.g. 0412345678 → (041) 234-5678), Messaging::formatNumber() on
     * alert pages. Both are REDCap functions, used only if this version has them.
     */
    protected static function phoneDisplays(string $phone): array {
        $out = array();
        if (strlen(preg_replace('/\D/', '', $phone)) < 6) return $out;
        if (function_exists('formatPhone')) $out[] = (string) \formatPhone($phone);
        if (class_exists('Messaging') && method_exists('Messaging', 'formatNumber')) $out[] = (string) \Messaging::formatNumber($phone);
        return array_values(array_filter(array_unique($out), function ($v) use ($phone) { return $v !== '' && $v !== $phone; }));
    }

    /**
     * Values to mask where piped text is shown (sent alerts): participantValues() plus every
     * record's values of the masked text fields (text, notes, calculated), with dates also
     * as displayed. Read once per request.
     */
    protected function knownValues(array $fields): array {
        if ($this->knownValuesCache !== null) return $this->knownValuesCache;
        $values = $this->participantValues($fields);
        $proj = $this->getProject()->getREDCapProjectObject();
        $textFields = array();
        foreach ($fields as $f) {
            if (in_array($proj->metadata[$f]['element_type'] ?? '', array('text', 'textarea', 'calc'), true)) $textFields[] = $f;
        }
        if (!empty($textFields)) {
            $data = \REDCap::getData(array('project_id' => $this->getProjectId(), 'return_format' => 'json-array', 'fields' => $textFields));
            foreach ((array) $data as $row) {
                foreach ($textFields as $f) {
                    if (!isset($row[$f]) || $row[$f] === '') continue;
                    foreach (Masker::displayVariants((string) $row[$f]) as $variant) $values[] = $variant;
                }
            }
        }
        return $this->knownValuesCache = array_values(array_unique($values));
    }

    /**
     * Email Logging search results: drop the emails found only through hidden values (the
     * search words are looked for again in each email once it's masked), then mask the rest.
     */
    protected function maskEmailSearch(string $out, array $fields, string $mask, array $terms, string $target): string {
        global $lang;
        preg_match_all(Masker::EMAIL_HASH_PATTERN, $out, $m);
        $hashes = array_values(array_unique($m[1]));
        $values = $this->knownValues($fields);
        $keep = $this->emailLogKeep();
        $keepHashes = array();
        if (empty($terms)) {
            $keepHashes = $hashes;
        } elseif (!empty($hashes)) {
            $marks = implode(',', array_fill(0, count($hashes), '?'));
            $q = $this->query('select hash, sender, recipients, email_cc, email_bcc, email_subject, message
                from redcap_outgoing_email_sms_log where project_id = ? and hash in ('.$marks.')',
                array_merge(array($this->getProjectId()), $hashes));
            while ($row = $q->fetch_assoc()) {
                if (Masker::keepEmailSearchResult($row, $terms, $target, $values, $keep, $mask)) $keepHashes[] = (string) $row['hash'];
            }
        }
        return Masker::maskEmailSearchHtml($out, $keepHashes, $values, $keep, $mask,
            (string) ($lang['email_users_68'] ?? 'matching results'), (string) ($lang['email_users_65'] ?? 'No emails found'));
    }

    /**
     * Addresses that stay visible in Email Logging (staff): the project's users' email
     * addresses, addresses typed into its alerts, and every sender of its emails (senders
     * are set by the project or REDCap, never by a participant's field). Read once per request.
     */
    protected function emailLogKeep(): array {
        if ($this->emailLogKeepCache !== null) return $this->emailLogKeepCache;
        $pid = $this->getProjectId();
        $keep = $this->typedAlertAddresses();
        $q = $this->query('select i.user_email, i.user_email2, i.user_email3 from redcap_user_information i
            join redcap_user_rights r on r.username = i.username where r.project_id = ?', array($pid));
        while ($row = $q->fetch_assoc()) {
            foreach ($row as $v) if ($v !== null && $v !== '') $keep[] = (string) $v;
        }
        $q = $this->query('select distinct sender from redcap_outgoing_email_sms_log where project_id = ?', array($pid));
        while ($row = $q->fetch_assoc()) {
            if ($row['sender'] !== null && $row['sender'] !== '') $keep[] = (string) $row['sender'];
        }
        return $this->emailLogKeepCache = array_values(array_unique($keep));
    }

    /** Addresses and phone numbers typed into the project's alerts (staff), which stay visible in Logging. */
    protected function typedAlertAddresses(): array {
        $settings = array();
        $q = $this->query('select email_to, email_cc, email_bcc, phone_number_to from redcap_alerts where project_id = ?', array($this->getProjectId()));
        while ($row = $q->fetch_assoc()) {
            foreach ($row as $v) if ($v !== null && $v !== '') $settings[] = (string) $v;
        }
        return Masker::typedAddresses($settings);
    }

    // =====================================================================
    // Alerts sent to masked users
    // =====================================================================

    /**
     * username => email addresses and phone numbers of this project's masked users (never
     * admins, who are never masked). Used for alerts sent to them.
     */
    protected function maskedRecipients(int $project_id): array {
        $users = $this->getMaskedUsers();
        $roles = $this->getMaskedRoles();
        if (empty($users) && empty($roles)) return array();
        $out = array();
        $q = $this->query('select r.username, r.role_id, i.user_email, i.user_email2, i.user_email3, i.user_phone, i.user_phone_sms, i.super_user
            from redcap_user_rights r join redcap_user_information i on i.username = r.username
            where r.project_id = ?', array($project_id));
        while ($row = $q->fetch_assoc()) {
            if ((string) $row['super_user'] === '1') continue;
            $role = (string) ($row['role_id'] ?? '');
            $masked = $role !== '' ? in_array($role, $roles, true) : in_array(strtolower((string) $row['username']), $users, true);
            if (!$masked) continue;
            $addresses = array();
            foreach (array('user_email', 'user_email2', 'user_email3', 'user_phone', 'user_phone_sms') as $key) {
                if (trim((string) ($row[$key] ?? '')) !== '') $addresses[] = trim((string) $row[$key]);
            }
            if (!empty($addresses)) $out[strtolower((string) $row['username'])] = $addresses;
        }
        return $out;
    }

    /**
     * Saving an alert (Edit alert dialog, any user): if it goes to a masked user (To, CC,
     * BCC, typed addresses or SMS numbers) or, from REDCap 17.6, to a masked role
     * (role-based recipients), "Prevent piping of data for Identifier fields" is saved as
     * ticked, whatever was posted. REDCap reads the box as ticked if it's in the request at
     * all (Alerts::saveAlert in 17.5.0).
     */
    protected function forceAlertPiping(int $project_id): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        $settings = array();
        foreach (array('email-to', 'email-cc', 'email-bcc', 'phone-number-to') as $key) {
            foreach (array($key, $key.'-freeform') as $k) {
                if (isset($_POST[$k]) && is_scalar($_POST[$k])) $settings[] = (string) $_POST[$k];
            }
        }
        $recipients = $this->maskedRecipients($project_id);
        if (!empty(Masker::maskedAlertRecipients($settings, $recipients))
            || !empty(Masker::maskedAlertRoles($_POST['roles'] ?? null, array_keys($this->alertRoleLabels($project_id, $recipients))))) {
            $_POST['prevent-piping-identifiers'] = '1';
        }
    }

    /**
     * Role-based recipients (17.6+) that reach a masked user, as role ID => how the note and
     * warnings name them: each masked role, and REDCap's "All project users" choice
     * (role_id all_project_users) when the project has a masked user with an address.
     */
    protected function alertRoleLabels(int $project_id, array $recipients): array {
        $out = array();
        foreach ($this->maskedRoleLabels($project_id) as $id => $name) {
            $out[(string) $id] = 'users in the role "'.$name.'"';
        }
        if (!empty($recipients)) {
            $out[self::ALL_USERS_ROLE] = implode(', ', array_keys($recipients)).' (via "All project users")';
        }
        return $out;
    }

    /** Alerts page: the script that ticks and locks the box in the Edit alert dialog. */
    protected function alertsPageScript(int $project_id): void {
        $recipients = $this->maskedRecipients($project_id);
        $roles = $this->alertRoleLabels($project_id, $recipients);
        if (empty($recipients) && empty($roles)) return;
        $this->addScript('js/alerts.js', 'IdentifierMaskingEM.initAlerts', array(
            'recipients' => (object) $recipients,
            'roles' => (object) $roles,
            'pageFlag' => self::ALERTS_FLAG,
            'note' => 'Ticked by Identifier Masking: {users} can\'t see identifier fields, so this can\'t be unticked while they receive this alert. All recipients get it without identifier values.',
            // Shown under "Message Attachments": REDCap attaches files as stored, whatever the
            // "Prevent piping" box says (Alerts::setAttachmentsREDCapVar, 17.5.0).
            'attachmentNote' => 'Attachments are sent unchanged to every recipient, including {users}, who can\'t see identifier fields. Files such as PDF snapshots may contain identifiers that aren\'t masked.',
        ));
    }

    /** role ID => role name, for the masked roles. */
    protected function maskedRoleLabels(int $project_id): array {
        $masked = $this->getMaskedRoles();
        if (empty($masked)) return array();
        $out = array();
        $q = $this->query('select role_id, role_name from redcap_user_roles where project_id = ?', array($project_id));
        while ($row = $q->fetch_assoc()) {
            if (in_array((string) $row['role_id'], $masked, true)) $out[(string) $row['role_id']] = (string) $row['role_name'];
        }
        return $out;
    }

    /** Whether this REDCap saves role-based alert recipients (redcap_alerts.roles, 17.6+). */
    protected function alertsHaveRoles(): bool {
        $row = $this->query("select count(*) as n from information_schema.columns
            where table_schema = database() and table_name = 'redcap_alerts' and column_name = 'roles'", array())->fetch_assoc();
        return (int) ($row['n'] ?? 0) > 0;
    }

    /**
     * Saved alerts that go to a masked user or masked role without "Prevent piping of data
     * for Identifier fields" (saved before the module, before the user or role was masked,
     * or by CSV upload or copy).
     */
    protected function alertWarnings(int $project_id): array {
        $recipients = $this->maskedRecipients($project_id);
        $roles = $this->alertRoleLabels($project_id, $recipients);
        if (empty($recipients) && empty($roles)) return array();
        $withRoles = !empty($roles) && $this->alertsHaveRoles();
        $out = array();
        $q = $this->query('select alert_id, alert_title, email_to, email_cc, email_bcc, phone_number_to'.($withRoles ? ', roles' : '').' from redcap_alerts
            where project_id = ? and (email_deleted is null or email_deleted = 0) and (prevent_piping_identifiers is null or prevent_piping_identifiers = 0)
            order by alert_id', array($project_id));
        while ($row = $q->fetch_assoc()) {
            $who = Masker::maskedAlertRecipients(array((string) $row['email_to'], (string) $row['email_cc'], (string) $row['email_bcc'], (string) $row['phone_number_to']), $recipients);
            if ($withRoles) {
                foreach (Masker::maskedAlertRoles($row['roles'] ?? null, array_map('strval', array_keys($roles))) as $id) {
                    $who[] = $roles[$id];
                }
            }
            if (empty($who)) continue;
            $title = trim((string) $row['alert_title']);
            $out[] = 'Alert '.($title === '' ? '' : '"'.$title.'" ').'(A-'.$row['alert_id'].') goes to '.implode(', ', $who)
                .', who can\'t see identifier fields, but doesn\'t have "Prevent piping of data for Identifier fields" ticked. Open the alert and save it to tick it.';
        }
        return $out;
    }

    /** Stats & Charts plots: masked fields are left out of the request (no plot, no values). */
    protected function removePlotFields(array $fields): void {
        if (!isset($_POST['fields'])) return;
        if (is_array($_POST['fields'])) {
            $_POST['fields'] = array_values(array_diff($_POST['fields'], $fields));
        } else {
            $_POST['fields'] = implode(',', array_diff(explode(',', (string) $_POST['fields']), $fields));
        }
    }

    // =====================================================================
    // Page scripts
    // =====================================================================

    /**
     * Add a module script and call its init function with $config. The config includes
     * text typed by users (the mask text, field names), so it's encoded with every <, >,
     * &, ' and " as a \u code: it can't end the script early, and the scripts put text on
     * the page with jQuery .text(), never as HTML.
     */
    protected function addScript(string $file, string $init, array $config): void {
        $json = json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) return;
        echo '<script src="'.htmlspecialchars($this->getUrl($file), ENT_QUOTES).'"></script>';
        echo '<script>'.$init.'('.$json.');</script>';
    }

    // =====================================================================
    // Checks and warnings
    // =====================================================================

    protected function setupChecks(int $project_id): array {
        $proj = $this->getProject($project_id)->getREDCapProjectObject();
        $labels = array();
        $q = $this->query('select m.descrip, m.custom_event_label from redcap_events_metadata m
            join redcap_events_arms a on a.arm_id = m.arm_id where a.project_id = ? and m.custom_event_label is not null', array($project_id));
        while ($row = $q->fetch_assoc()) $labels['The custom event label of "'.$row['descrip'].'"'] = (string) $row['custom_event_label'];
        $q = $this->query('select r.form_name, r.custom_repeat_form_label from redcap_events_repeat r
            join redcap_events_metadata m on m.event_id = r.event_id join redcap_events_arms a on a.arm_id = m.arm_id
            where a.project_id = ? and r.custom_repeat_form_label is not null', array($project_id));
        while ($row = $q->fetch_assoc()) {
            $where = ($row['form_name'] === null || $row['form_name'] === '') ? 'A repeating event' : 'The repeating instrument "'.$row['form_name'].'"';
            $labels[$where.'\'s instance label'] = (string) $row['custom_repeat_form_label'];
        }
        $checks = Masker::setupChecks(
            $proj->metadata, (string) $proj->table_pk,
            (string) ($proj->project['custom_record_label'] ?? ''),
            (string) ($proj->project['secondary_pk'] ?? ''),
            !empty($proj->project['secondary_pk_display_value']),
            $labels
        );
        foreach ($this->alertWarnings($project_id) as $text) $checks[] = array('level' => 'warning', 'text' => $text);
        return $checks;
    }

    /**
     * Warnings for the User Rights page: the setup problems, plus masked users and roles
     * whose stored rights still allow Full Data Set exports (changed by CSV upload or the
     * API after the box was ticked). Browser pages already treat those as lowered, but API
     * exports use the stored rights.
     */
    protected function userRightsWarnings(int $project_id): array {
        $out = array();
        foreach ($this->setupChecks($project_id) as $check) {
            if ($check['level'] === 'warning') $out[] = $check['text'];
        }
        $users = $this->getMaskedUsers();
        $roles = $this->getMaskedRoles();
        if (!empty($roles)) {
            $q = $this->query('select role_id, role_name, data_export_instruments from redcap_user_roles where project_id = ?', array($project_id));
            while ($row = $q->fetch_assoc()) {
                if (!in_array((string) $row['role_id'], $roles, true)) continue;
                if (self::rightsTooHigh((string) $row['data_export_instruments'])) {
                    $out[] = 'Role "'.$row['role_name'].'" has "Hide identifier fields" ticked but also Full Data Set export (changed outside the Edit role dialog). Open the role and save it to lower it.';
                }
            }
        }
        if (!empty($users)) {
            $q = $this->query('select username, data_export_instruments from redcap_user_rights where project_id = ? and role_id is null', array($project_id));
            while ($row = $q->fetch_assoc()) {
                if (!in_array(strtolower((string) $row['username']), $users, true)) continue;
                if (self::rightsTooHigh((string) $row['data_export_instruments'])) {
                    $out[] = 'User "'.$row['username'].'" has "Hide identifier fields" ticked but also Full Data Set export (changed outside the Edit user dialog). Open the user and save them to lower it.';
                }
            }
        }
        return $out;
    }

    /** data_export_instruments is "[form,right][form,right]"; right 1 = Full Data Set. */
    public static function rightsTooHigh(string $exportInstruments): bool {
        return (bool) preg_match('/\[[^,\]]+,'.self::EXPORT_FULL.'\]/', $exportInstruments);
    }

    /** The checks as HTML for the Configure dialog (texts are escaped). */
    public static function checksHtml(array $checks): string {
        $html = '';
        $styles = array(
            'ok' => array('#1d5e1d', '&#10004; '),
            'info' => array('#1f4e79', '&#9432; '),
            'warning' => array('#7a4b00', '&#9888; '),
        );
        foreach ($checks as $check) {
            $style = $styles[$check['level']] ?? $styles['warning'];
            $html .= '<div style="margin-top:6px;color:'.$style[0].'">'
                .$style[1].htmlspecialchars($check['text'], ENT_QUOTES).'</div>';
        }
        return $html;
    }
}
