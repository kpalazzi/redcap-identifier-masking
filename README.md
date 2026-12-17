# Identifier Masking

A REDCap module that hides the values of Identifier fields from selected users and roles, while they remain visible for the rest of the users. 

Confidentiality of identifiable data has (to date) been handled on export using REDCap's own "Remove all identifier fields" export options, and for data entry/visibility, by placing them on an instrument and then hiding the whole instrument from users. If not on a hidden instrument, fields tagged as Identifiers could be edited or viewed within forms, surveys, and reports, and even if on a hidden instrument, could still be viewed in Logging, survey distribution, and other pages. 

This module adds a **Hide identifier fields** box to the User Rights dialog. For users or roles with it ticked, identifier values are masked across the whole project, and can't be edited in forms.

## Prerequisites
- REDCap >= 14.6.4 (LTS >= 15.0.9), the first versions supporting Module Framework version 16
- REDCap Module Framework version 16

## Easy Installation
- Install the Identifier Masking module from the Consortium [REDCap Repo](https://redcap.vanderbilt.edu/consortium/modules/index.php) from the control center.
- Go to **Control Center > External Modules**, enable Identifier Masking, then enable it on each project that needs it.

## Manual Installation
- Clone this repo into `<redcap-root>/modules/identifier_masking_v1.0.0`.
- Go to **Control Center > External Modules**, enable Identifier Masking, then enable it on each project that needs it.

## Usage

1. Mark appropriate fields as Identifiers (**Identifier? Yes** in the Online Designer, or the Identifier column of the Data Dictionary) e.g. names, dates of birth, MRNs and emails.
2. On the **User Rights** page, open a user or role and tick **Hide identifier fields**. Users with rights to edit User Rights can set it; administrators are never masked. Downloading/uploading the users and roles assignments (CSV) will include a `hide_identifier_fields` column (1/0).

Selecting the **Hide identifier fields** box also reduces "Full Data Set" export rights to "Remove all identifier fields".

![](img/user_rights.png)

## What is masked

For masked users:

| Where | What happens |
|---|---|
| Data entry forms, Record Home, Record Status Dashboard | Values shown as the mask text and can't be changed, and their Data History and field comments are hidden; identifier file upload fields can't be downloaded or replaced. Values piped into labels, event labels and repeating instance labels are masked. |
| Reports, Stats & Charts | Cells masked; identifier fields have no plots or high/low values. |
| Record search | Identifier fields can't be searched, and matches found only through them are dropped. |
| Logging, Email Logging, Notification Log | Values, piped values, comments on identifier fields and participants' addresses masked, including the Logging and Notification Log CSV downloads. Email attachments can't be downloaded. |
| Field Comment Log, Resolve Issues (Data Resolution Workflow) | Comments and data queries on identifier fields are left out, including the CSV downloads, and can't be opened, added, edited or deleted. |
| Survey Distribution Tools | Participant emails and phones masked, including in Compose survey invitations. Adding or editing participants, and the participant and invitation log exports, are blocked. |
| Exports, API, PDFs | Handled by REDCap's "Remove all identifier fields" export right. PDF snapshots saved to a file upload field aren't (see Limitations). |

Fields that copy an identifier without being marked as one (e.g. a `@CALCTEXT` that joins first and last name) are masked too, and listed in the setup checks so they can be marked. Fields calculated from an identifier without copying it (e.g. age from date of birth) stay visible.

## What masked users see

### Record Status Dashboard
If it includes identifier fields, the record's label (Custom Record Label and Secondary Unique Field) is masked.

![](img/record_status_dashboard.png)

### Forms, Record Home
Identifier fields show the mask text and can't be edited, with a note at the top of the form. 

![](img/masked_formview.png)

### Logging
Logging shows the mask text in place of identifier values, including in sent alerts.

![](img/masked_logging.png)

### Survey Distribution tools
The survey Participant List shows the mask text in place of emails and phone numbers.

![](img/surveydisttools.png)


### Surveys

A survey page can't be masked: it doesn't know who opened it, and the participant needs to see to enter data. On a survey-enabled form that shows identifiers, masked users see a yellow warning, and the **Open survey** options are greyed out. The Survey Access Code, QR code and Survey Queue still work, so the warning reminds them to open the survey only when needed and handle what they see according to good clinical practice (GCP).

![](img/masked_surveyview.png)
![](img/surveyoptions.png)

### Alerts

If an alert goes to a masked user or role (To, CC, BCC, phone numbers, or role-based recipients in REDCap 17.6+, including "All project users"), **Prevent piping of data for Identifier fields** is selected and locked. Every recipient of that alert then gets it without identifier values.

This setting only covers the alert's subject and message. Attachments, including PDF snapshots attached from a file upload field, are sent as they are and may contain identifiers that aren't masked. The yellow note on the Alerts & Notifications page, and a yellow warning under **Message Attachments** in the alert, say so.

## Configuration

**External Modules > Identifier Masking > Configure** (users with Project Design and Setup rights).

![](img/configuration.png)

| Setting | Default | Values and limitations |
|---|---|---|
| **Identifier setup checks** | – | Read-only. Lists what to check in the project's setup, e.g. a record ID or calculated field that holds an identifier but isn't marked as one. Warnings are also shown on the User Rights page. |
| **Mask text** | `***` | The text shown in place of each hidden value. Up to 20 characters; blank uses the default. Changing it only changes what's shown; nothing stored changes. |

Masking for Users or Roles is set on the User Rights page, not in the configuration. 


## Limitations

- The record ID itself isn't masked. Recommended to use study numbers, not MRNs or names, as record IDs.
- Survey pages aren't masked (see Surveys).
- Pages added by other modules aren't masked.
- Information within PDFs isn't masked. Alert attachments are sent to every recipient unchanged (see Alerts), and a PDF snapshot saved to a file upload field holds the full values of the forms it covers. Mark any file upload fields as an Identifier so masked users can't download them.
- Comments on other fields aren't masked, and anyone who can see that field's form can read them. Don't write identifying information in field comments or data queries.
- With the Data Resolution Workflow, the status counts on Resolve Issues and the Resolution Metrics page still include data queries on identifier fields (counts and field names only, not their text).
- A value changed after an email was sent isn't masked in that email's log, because the old value isn't known. Images in emails aren't masked.
- The module masks values from the pages REDCap sends; it doesn't change what's stored or what administrators see. It supports, but doesn't replace, limiting who has access to the project.

## AI assistance
Development of this project has made extensive use of AI assistance. AI tools, primarily Claude Pro, have been used throughout the development process, including for discussion and refinement of design and architecture, implementation and refactoring of code, debugging and review, and preparation and revision of documentation.

The extent and nature of this assistance vary across the project and are not attributed to individual commits. AI-generated suggestions and contributions are reviewed, adapted, and integrated as part of the normal development process.

Responsibility for the design, implementation, maintenance, and released software remains entirely with the project maintainer.

## Acknowledgments

Developed by Kerrin Palazzi, Hunter Medical Research Institute.
