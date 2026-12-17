# Change Log
All notable changes to Identifier Masking will be documented in this file.


## [1.0.0] - 2026-12-17
### Summary
 - First release of Identifier Masking.
 - A "Hide identifier fields" box in the User Rights Edit user and Edit role dialogs; a user in a role follows the role's box, and administrators are never masked. Ticking it lowers "Full Data Set" export rights to "Remove all identifier fields".
 - For masked users, values of Identifier fields, and of fields that copy them, are shown as the mask text (default `***`) and can't be edited, on data entry forms, Record Home, the Record Status Dashboard, reports, Stats & Charts, record search, Logging, Email Logging, the Notification Log and the Survey Distribution Tools, including the Custom Record Label, Secondary Unique Field, event labels and repeating instance labels. Field comments and data queries on Identifier fields are hidden on forms, the Field Comment Log and Resolve Issues, and masked in Logging.
 - Survey-enabled forms that show identifiers have a yellow warning for masked users, and their "Open survey" options are greyed out.
 - Alerts that go to a masked user or role, including role-based recipients in REDCap 17.6+, have "Prevent piping of data for Identifier fields" selected and locked, with a reminder on the Alerts & Notifications page. Because that setting doesn't cover attachments, the reminder and a warning under "Message Attachments" say attachments (e.g. PDF snapshots) are sent unchanged.
 - The User Rights users and roles CSV files include a `hide_identifier_fields` column, which uploads read.
 - Setup checks in the Configure dialog and on the User Rights page list setup issues: a record ID that isn't marked as an Identifier, fields that copy identifiers without being marked, fields calculated from identifiers, and alerts to masked users without the piping box ticked.
 - Requires REDCap 14.6.4 or later (Module Framework version 16).
