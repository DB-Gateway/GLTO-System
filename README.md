# Gateway LTO System (GLS)

Set `APP_VERSION` in `.env` (currently `1.0`) to update the version displayed throughout the website. The sidebar and authentication pages share this setting. If configuration is cached, run `php artisan config:clear` after changing it.

## Notifications

The top-bar bell shows unread updates and history. For LTO Supervisors and LTO Staff, **Area / Region** is locked to the account's assigned region. Other accounts can filter their available regions. Recipients follow the same staff assignment, branch, and brand scopes as the linked workflows. Incoming transfer alerts use the destination area. Transfer decisions notify the origin, and assignment alerts go to a selected processor in the destination area.

The inbox covers payment and short payment requests, area transfers, registration, signed customer transmittals, and dealer receiving. Pending steps get a reminder as they approach four calendar days and an overdue reminder after that, using Manila time. Pending payment requests and transfers can generate reminders for existing records. Workflow updates appear as they happen.

Run `composer install` and `php artisan migrate` when updating an installation. Enable desktop push on HTTPS or localhost. Generate a key pair with `php artisan webpush:setup --subject=mailto:admin@example.com`, then run `php artisan queue:work database --queue=notifications` and enable **Desktop notifications** in the bell on each device. Run Laravel's scheduler every minute to check reminders while the app is closed. The inbox also checks reminders when opened.

On XAMPP for Windows, start the notification worker from a PowerShell session with the bundled OpenSSL configuration.

```powershell
$env:OPENSSL_CONF = 'C:\xampp\php\extras\ssl\openssl.cnf'
php artisan queue:work database --queue=notifications
```

**Gateway LTO System - GLS** is an enterprise vehicle registration and fund management platform built with **Laravel 12**, **Laravel Breeze**, and **MariaDB / MySQL**. It adheres to the signature Gateway Motors UI design system (dark ambient login with glowing beams, navy & red enterprise dashboard, brand logos carousel, and official paper document rendering).

---

## 🚀 System Credentials & Roles

| Role | Email / Username | Default Password | Dealership / Department / Area |
| :--- | :--- | :--- | :--- |
| **ITAdmin** | `admin@glps.gateway.com` / `itadmin` | `password` | Head Office (Full System Control) |
| **LTO Supervisor (NCR)** | `supervisor@glps.gateway.com` / `ltosupervisor` | `password` | LTO NCR Department |
| **LTO Supervisor (South Luzon)** | `supervisor.southluzon@glps.gateway.com` / `supervisor.southluzon` | `password` | LTO South Luzon Department |
| **LTO Supervisor (North Luzon)** | `supervisor.northluzon@glps.gateway.com` / `supervisor.northluzon` | `password` | LTO North Luzon Department |
| **LTO Supervisor (Palawan)** | `supervisor.palawan@glps.gateway.com` / `supervisor.palawan` | `password` | LTO Palawan Department |
| **LTO Supervisor (Negros)** | `supervisor.negros@glps.gateway.com` / `supervisor.negros` | `password` | LTO Negros Department |
| **LTO Supervisor (Isabela)** | `supervisor.isabela@glps.gateway.com` / `supervisor.isabela` | `password` | LTO Isabela Department |
| **LTO Supervisor (Cagayan de Oro)** | `supervisor.cdo@glps.gateway.com` / `supervisor.cdo` | `password` | LTO Cagayan de Oro Department |
| **LTO Supervisor (Davao)** | `supervisor.davao@glps.gateway.com` / `supervisor.davao` | `password` | LTO Davao Department |
| **LTO Supervisor (Cebu)** | `supervisor.cebu@glps.gateway.com` / `supervisor.cebu` | `password` | LTO Cebu Department |
| **LTO Supervisor (Camarines Sur)** | `supervisor.camsur@glps.gateway.com` / `supervisor.camsur` | `password` | LTO Camarines Sur Department |
| **LTO Staff (NCR)** | `staff.ncr@glps.gateway.com` / `staff.ncr` | `password` | LTO NCR Department |
| **LTO Staff (South Luzon)** | `staff.southluzon@glps.gateway.com` / `staff.southluzon` | `password` | LTO South Luzon Department |
| **LTO Staff (North Luzon)** | `staff.northluzon@glps.gateway.com` / `staff.northluzon` | `password` | LTO North Luzon Department |
| **LTO Staff (Palawan)** | `staff.palawan@glps.gateway.com` / `staff.palawan` | `password` | LTO Palawan Department |
| **LTO Staff (Negros)** | `staff.negros@glps.gateway.com` / `staff.negros` | `password` | LTO Negros Department |
| **LTO Staff (Isabela)** | `staff.isabela@glps.gateway.com` / `staff.isabela` | `password` | LTO Isabela Department |
| **LTO Staff (Cagayan De Oro)** | `staff.cdo@glps.gateway.com` / `staff.cdo` | `password` | LTO Cagayan De Oro Department |
| **LTO Staff (Davao)** | `staff.davao@glps.gateway.com` / `staff.davao` | `password` | LTO Davao Department |
| **LTO Staff (Cebu)** | `staff.cebu@glps.gateway.com` / `staff.cebu` | `password` | LTO Cebu Department |
| **LTO Staff (Camarines Sur)** | `staff.camsur@glps.gateway.com` / `staff.camsur` | `password` | LTO Camarines Sur Department |

Dealers have access to their assigned dealership branch and its area. ITAdmin can manage branch accounts. The branch catalog assigns each dealership to its established LTO service area; the regional dealer login fixtures are retired. Run `php artisan migrate` to disable those old accounts and rename existing dealer usernames, then run `php artisan db:seed --class=RegionalDealerAccountsSeeder` to provision branch accounts. New development usernames use `dealer-admin.` followed by the lowercase branch name without spaces or punctuation (for example, `dealer-admin.kiaotis`). Generated account email aliases retain the `dealer.` prefix (for example, `dealer.kiaotis@glps.gateway.com`). Their initial password is `password`, and they must change it at first sign-in. Existing branch passwords and inactive status are preserved.

> **Note**: The login screen supports entering either **Username** or **Email Address**, with quick demo-fill buttons on the login card. Public account registration is disabled. The development seed creates one LTO Supervisor and one LTO Staff account for each listed area; Liason is not an account role. Only an active **ITAdmin** can create or manage user accounts. ITAdmin can use **User Accounts → Reset Password** for any user without knowing their old password. New accounts and password resets require a password-change modal at sign-in; users must enter their temporary password and choose a different password before accessing the application. Passwords require at least 8 characters. Existing accounts retain access until their password is reset. Run `php artisan migrate` when updating an existing installation.

---

To reset a user's password, open **User Accounts > Reset Password > Reset to Default**. The default uses the account's stored role verbatim, for example `Gateway$LTO Staff$@2026` or `Gateway$ITAdmin$@2026`. The user must choose a different password at the next sign-in.

## 🗄️ Database & Environment

- **Database Engine**: MariaDB / MySQL
- **Database Name**: `gateway_lto_processing_system`
- **Application URL**: `http://localhost/JR-files/GLS/public/`

### Database and upload backups

Active ITAdmin accounts can open **Administration > Database Backup** to download a recovery snapshot. Each snapshot ZIP contains `database.sql`, a `manifest.json`, the saved files organized by storage disk, and the originals captured since the previous completed snapshot. New uploads get an immediate private temporary copy. **Download Temporary Copies** retrieves the originals still waiting for the next snapshot. Recovery snapshots reuse stored copies of unchanged files and remain individually downloadable.

The same page offers **Whole database** and **Selected tables** for a separate SQL download. Whole MySQL/MariaDB backups include views, triggers, routines, and events. Select related tables together when creating a partial backup. MySQL/MariaDB backups use `mysqldump` or `mariadb-dump`, found on PATH or in XAMPP's `mysql/bin` folder. Set `DATABASE_BACKUP_DUMP_BINARY` to the executable's full path if needed. The database account needs permission to read the schema, tables, views, triggers, routines, and events. SQLite installations also support SQL backups.

#### Deployment

1. Serve the Laravel `public/` directory. Use the same operating-system account for the PHP web process, Laravel scheduler, and initial backup command so they can read and write the private backup files. The default directory is `storage/app/private/recovery-backups`. For deployments with ephemeral application storage, set `RECOVERY_BACKUP_ROOT` to an absolute path on a persistent private volume outside the web root. Apply `.env` changes with `php artisan config:clear` or rebuild the configuration cache.
2. Run Laravel's scheduler every minute. The recovery task runs every four hours in Manila time. On Linux, add a cron entry using your project's absolute path and PHP binary.

   ```cron
   * * * * * cd /var/www/gateway && /usr/bin/php artisan schedule:run
   ```

   On Windows/XAMPP, create a Task Scheduler action that runs `C:\xampp\php\php.exe`, uses `artisan schedule:run` as its arguments, and sets **Start in** to the deployed project directory. Set a trigger that repeats every minute indefinitely.

3. Run `php artisan backup:run` to create the first snapshot and confirm that its ZIP appears on the backup page. Use `php artisan schedule:list` to verify the recurring task. Review the application logs if a scheduled backup fails.

To recover, import `database.sql` into an empty database on the same database engine and restore each `files/<disk>/` directory into its corresponding Laravel disk root. Use the manifest to locate saved paths and the `uploads/` directory to recover original files. Keep downloaded archives private because they contain uploaded documents and database records, including password hashes.

### Vehicle fee estimates from the 2026 costing workbook

The checked full breakdowns from `Frebies Costing (All Brands) 2026 (lto).xlsx` are stored in `database/data/vehicle_lto_costing_2026.csv`, with the original sheet, row, model labels and totals. Honda's separate 2024 table is excluded. Most priced rows use LTO + PNP 200 + MISC 750 + convenience 60. Honda uses LTO + convenience 60 + service 1399, with no PNP/MISC charges in that schedule. MG and Geely's North Luzon notes (MG!C23 and Geely!D18) specify LTO + service 1499 + convenience 60. Variant matching keeps hybrid, PHEV and EV prices separate. BAIC and the priced models are available in the vehicle catalog and fee presets.

Run `php artisan migrate` to add the convenience/service fields. Run `php artisan fees:import-costing --dry-run` to preview, then `php artisan fees:import-costing` to add missing priced presets and update all five fee components. The import creates a private JSON backup under `storage/app/private/fee-costing-backups/` before saving, runs in a transaction, and can be rerun without duplicates. It preserves vehicle records and saved payment requests. New requests use and save the full breakdown; existing requests retain their original amounts. Regional PNP/MISC rates remain the fallback for models without a full model preset. Opening the fee page fills missing presets without overwriting later manual edits.

The workbook has no LTO prices for Changan's nine listed models or Suzuki Swift. Existing estimates for these models are retained; blank prices are not imported as zero. The fee page shows all five components, totals, source ranges and missing source prices. Model edits recompute the total and override area fallback amounts.

For new RFPs, convenience fees apply per vehicle only when **Rehistro PH** is selected as the Processing Channel. **Gateway Liason** waives the convenience component. The vehicle rows, fee summary, preview, saved request totals and fee snapshots follow the selected channel. The underlying fee presets and existing requests keep their saved values.

---

## 📋 Standard LTO Processing Workflow

1. **Vehicle Information**:
   - Vehicle forms, detail pages, and exports follow the **Proposed template** sheet in `GLS_Proposed_Template.xlsx`.
   - Workbook columns are **BRANCH**, **AREA REGION**, **MODEL**, **COLOR**, **RELEASE DATE**, **CS NO**, **ENGINE NO**, **CHASIS NO**, **CUSTOMER NAME**, and **STATUS**. Both **CHASIS NO** (as supplied) and **CHASSIS NO** are accepted. YANA Status has two choices: **For Request** and **Completed**.
   - Branch contains brand and location, such as **HYUNDAI MAKATI** or **HONDA CAINTA**, chosen from the dealership catalog. Brand, Branch, and Area selections are linked. Region is a separate area value such as **NCR**, **SOUTH LUZON**, or **NORTH LUZON**. Branch, region, model, CS No., and customer name are required; color, release date, engine number, and chassis number are optional.
   - The LTO vehicle table starts with **Customer name**, **CS no**, **Model**, **Color**, **Branch / Brand** in one cell, and **Area**, followed by the remaining template fields. Click a column header to sort ascending; click it again to reverse the order. Sorting covers the filtered results across pages.
   - Search covers these vehicle fields, with a separate branch filter. The dashboard summarizes vehicles by branch, model, color, and release date.
2. **Offline YANA Excel Import & Export**:
   - Download daily releases from YANA, then upload the Excel (`.xlsx`) file in LTO Records. This process runs locally without connecting to YANA. Use the **Proposed template** sheet, or a single-sheet workbook with the same headings.
   - Download **Excel Template** for three sheets: **Proposed template** (the ten import columns), **Branch - Guide** (Brand/Branch/Area), and **Vehicle - Guide** (all brand models and colors in one reference sheet). Guide rows are grouped by brand, with filters and frozen headings. The import sheet stays free of preset prompts and dropdown restrictions; requirements remain on the website. The two guide sheets are not imported.
   - **Minimum 5 importing requests:** upload at least five vehicle entries with distinct CS numbers. Headers and blank rows do not count. Every Branch must use a listed canonical name and its assigned Area. Brand is recognized from Branch; an optional **BRAND** column must match the listed brand. Status must be exactly **For Request** or **Completed**. Case and repeated spaces in Branch/Area are normalized; status capitalization and internal spacing must match exactly.
   - If any entry violates a requirement, the entire upload fails without saving records or staging a partial import. A modal lists worksheet rows, invalid values, reasons, and close spelling suggestions. Correct the workbook and upload again; source statuses cannot be replaced on the review page. Valid **For Request** rows import immediately when their models and colors are recognized. Valid **Completed** entries and unfamiliar model/color pairs retain a confirmation step. **Cancel Import** discards that pending upload.
   - CS No. identifies an existing visible vehicle for updates. Regional account restrictions remain enforced. Other sheets in a multi-sheet workbook and columns outside the vehicle fields (apart from the optional BRAND validation column) are not imported.
   - Excel exports remove **Status Uploaded** and display **OR** (`Yes` or `No`), **CR** (`Yes` or `No`), and **PHYSICAL PLATE** (`Yes` or `No`) confirmation alongside **Current Status**, which follows the registration workflow. Existing identifiers, including leading zeroes, are preserved. Export filenames include GLS, the report name, the export date and time in Asia/Manila, and the exporting user's name, for example `GLS_LTO_Table_Export_2026-10-28_15-04-05_Juan_Dela_Cruz.xlsx`.
   - Each Completed vehicle has separate OR and CR drop zones with Choose File controls. Each document saves automatically to the pending import; both are required before confirming. Pending reviews are linked to the uploader's account for 7 days, survive logout/browser closure, and appear on the dashboard with **Continue import** and **Cancel import**. Confirmation, cancellation, replacement, or a later upload deletes the draft and staged documents. Laravel's scheduler also prunes expired uploads hourly; run the normal `php artisan schedule:run` task every minute on deployed installations.
3. **Separate Check / Petty Cash Requests**:
   - In **LTO Records**, open a unit's three-dot action menu and choose **RFP Registration** or **RFP Short payment**. The table changes to request details: automatic Branch and Area, manually entered Request date, editable Request Series Code and To, and From/Payee dropdowns. Bulk **Proceed to Request** uses the same table entry flow.
   - **Preview request** carries the entered values into the RFP preview without creating a payment request or reserving a series number. Click **Edit details** to change the form, then **Review preview** and **Submit request**. Branch and To are saved with the request snapshot and displayed on the saved voucher. Edited series codes must match the brand, area and request month/year, and must be unused. Session drafts expire after 30 minutes.
   - Only **active LTO Staff** can select vehicles, **Proceed to Request**, create registration or short-payment RFPs, or import RFP PDFs. This restriction also applies to direct URLs and submissions; ITAdmin and LTO Supervisor accounts do not bypass it.
   - Existing operational vehicle data remains in the database for compatibility with saved requests and integrations. It is excluded from vehicle forms and exports, and vehicle edits preserve it.
   - For new vehicles, brand comes from the Branch brand prefix and vehicle information; the explicit Region determines area rates and automatic series allocation. Uploaded operational columns cannot override payment or processing fields.
4. **LTO / PNP / MISC Rates**:
   - Only active LTO Admins can view and edit the fee management page; other roles receive HTTP 403 when opening it directly. Fee lookup remains available to authenticated users for vehicle and payment forms.

Operational actions require an explicit role permission. LTO Staff and Supervisors can work with records and requests in their assigned area; both ITAdmin and LTO Admin can view across all areas. Dealers have view, export, and OR/CR download access for their assigned branch. Only ITAdmin can delete vehicles, requests, or user accounts. ITAdmin can also undo processing steps; each such deletion or undo requires the current ITAdmin password. ITAdmin can also manage user accounts and reset LTO data. Unknown and inactive roles cannot modify operational data.

---

## 🛠️ Key Commands

```bash
# Development only: rebuild every table, including user accounts
php artisan migrate:fresh --seed

# Recompile frontend assets
npm run build

# Start local server (if not using XAMPP Apache)
php artisan serve
```

## Reset LTO data (ITAdmin)

After updating the application, run `php artisan migrate` to add the table that preserves shared dropdown options.

Sign in as an active **ITAdmin** and choose **Administration > Reset LTO Data**. Review the counts, select the data to clear, enter your current password, and type `RESET LTO DATA`. **All operational LTO data** clears processing records, requests, documents, drafts, transfer and upload history, and read and unread notifications across all branches. It also removes staged and leftover uploads. New vehicles, requests, transfers, and transmittals receive database IDs starting at 1. The next monthly RFP number ends in `0001` and the first number in each request series is `001`.

Choose **LTO notifications** to clear inboxes on their own. Choose **Request numbering and database IDs** to restart IDs on empty operational tables and clear saved RFP and series counters. Where requests or series codes are still in use, new numbers follow the highest retained number in that series. Vehicle and payment item IDs keep counting up while cancelled upload history still references them. Account IDs, staff codes, browser subscriptions, fee references, and shared dropdowns are preserved.

Database deletions and dropdown preservation run in one transaction. File cleanup and the MySQL/MariaDB auto-increment reset run after commit. If either step fails, the reset page reports the incomplete work and the application log identifies the affected file or table.

Export any LTO records, download uploaded documents, and save any payment forms you need before confirming. The reset cannot be undone from the application. Do not use `migrate:fresh` for this operation because it also removes user accounts and reference data.

Run the reset feature checks against the configured in-memory test database with `php artisan test --filter=LtoDataResetTest`.

## RFP forms and PDF import/export

Run `composer install` and `php artisan migrate` after updating. LTO Staff can start **RFP Registration** and **RFP Short payment** from each vehicle's three-dot menu, enter header details in the table, then review the preview. The RFP list retains its request shortcuts. The **Area rates & payees** tab contains the supplied 2026 schedule for all ten areas, including payment channels, liaison officers, remarks, and average January-June sales.

Both RFP purposes use exactly the selected area's LTO + PNP + MISC amounts per unit. NCR starts at PHP 450 + PHP 200 + PHP 150 = PHP 800. Separate SOP and plate-ending amounts are excluded. Only active LTO Admins can edit area rates. Updated rates apply to new requests. Totals and words are calculated on the server. Saved requests retain their original amounts, rate schedule, and vehicle details.

**Export PDF** downloads the Gateway check/petty cash form with the top-left logo, a watermark on every page, pre-approval and signature fields, account amounts, and a supporting vehicle schedule. **Print form** opens the same PDF. Series numbers are reserved atomically when saving, separately for each brand/area/month/year; a preview does not consume a number. Dates default to Asia/Manila.

**Import PDF** accepts files up to 10 MB and opens an editable review before saving. Gateway-exported PDFs carry portable form data and unit details. External text PDFs fill recognized labels and a printed total where available. Scanned PDFs, including the supplied reference, require manual entry in the review form; OCR is not included. Imports always create a new pending request with a new series code, retain the source series separately, and never import approval status, user IDs, or vehicle database links.

Run the RFP checks with `php artisan test --filter=PaymentRequestTest` and the rate checks with `php artisan test --filter=RfpRatesTest`.

## CNC (Credit and Collection) accounts

Run `php artisan users:ensure-cnc` to assign the existing CNC account to Luzon and provision a VisMin account. The existing account keeps its sign-in credentials. The command prints the username, email, and random temporary password for each new account, and the user must change that password at first sign-in. Run the command from a private terminal. ITAdmin can also assign a CNC account to a group in **User Accounts**.

CNC accounts can access vehicles and their documents only within their assigned group's processing areas.

- **Luzon** covers NCR, South Luzon, North Luzon, Palawan, Isabela, and Camarines Sur.
- **VisMin (Visayas-Mindanao)** covers Negros, Cagayan de Oro, Davao, and Cebu.

Run `php artisan test --filter=CncProvisioningTest` for account provisioning checks.

## GM account

Run `php artisan users:ensure-gm` after applying migrations to provision one active, read-only GM account per dealership branch. Existing GM credentials are preserved; obsolete branch accounts are retired. If a branch's canonical username or email is already occupied, the command assigns a stable numeric suffix. ITAdmin can also assign the GM role through User Accounts.

GM accounts can review the dashboard, vehicle records, and RFPs, and export CSV/XLSX/PDF files. They can update their own profile/password. Server-side route checks block fee management, record creation, imports, operational edits, approvals, deletions, and user management. Fee management is limited to active LTO Admins, including when an ITAdmin, Dealer, or GM opens the URL directly.

Run `php artisan test --filter=GmAccessTest`, `php artisan test --filter=GmProvisioningTest`, and `php artisan test --filter=AreaFeeRateTest` for the GM permission and rate checks.

## Vehicle registration documents and supervisor closure

Run `php artisan migrate` after updating. Under **Payment Requests (RFP) > Request queue**, open an approved registration request. Each vehicle has its own **Official Receipt (OR)** and **Certificate of Registration (CR)** upload controls. PDF, JPG/JPEG, and PNG files are accepted, up to 10 MB per file. Files are attached to the specific vehicle line in the request, including imported vehicle snapshots; another vehicle's documents do not satisfy its checklist. Short payment RFPs retain their separate payment flow.

Only active LTO Staff can upload or replace documents. Partial uploads move the request to **Processing**. Once all vehicles have both documents and no outstanding correction requests, its status becomes **To be verified** automatically. Payment approval details are retained.

ITAdmin can assign the new **LTO Supervisor** role through **User Accounts**. Only an active LTO Supervisor can verify a vehicle's OR/CR pair, return it for correction with a reason, and confirm **Close request**. Every pair must be verified and every file must exist before the request can become **Completed**. Replacing either document clears that vehicle's verification. Returning documents for correction moves the request back to Processing until replacement. Completed requests preserve the closing supervisor and date and prevent document changes.

Development uploads use the private `registration_documents` disk at `storage/app/private/registration-documents`, outside the public storage link. Downloads require an authenticated, active LTO team member, GM, or the request's creator. The database records each file's storage disk/path, original filename, MIME type, size, and uploading user. Existing vehicle details and payment PDFs remain separate.

The local default needs no `.env` changes. To later use a QNAP share, mount it on the application host and set `REGISTRATION_DOCUMENTS_ROOT` to its private, writable absolute path; `REGISTRATION_DOCUMENTS_DISK=registration_documents` selects that configured disk. Run `php artisan config:clear` after configuration changes. Copy existing files, preserving their relative paths, before changing the root. A separately configured Laravel filesystem disk can instead be selected through `REGISTRATION_DOCUMENTS_DISK`; existing file entries retain their original disk.

Run `php artisan test --filter=VehicleRegistrationWorkflowTest` for upload, authorization, correction, verification, and closure checks.

### Local OCR for OR/CR verification

Manual vehicle entry and the Proposed workbook include **MV FILE / FILE NO**, **PLATE NUMBER**, and **ADDRESS**. Existing workbooks can still omit these columns, but all six identity fields (customer, engine, chassis, MV/file number, plate, address) must be complete before uploading registration documents. Customer names must be entered in ALL CAPS; lowercase input is rejected rather than converted.

The vehicle table also shows MV/file number, plate number, and address. New CR uploads for RFPs and staged imports require an explicit **Yes** or **No** answer to whether the vehicle has a physical plate. The answer is saved only when the CR is accepted. Imported CR uploads and replacements on the vehicle edit page instead use its saved **Physical plate availability**, without asking again or allowing the document upload to overwrite it. A disabled checkbox below the table's plate number shows this status. Clicking the indicator explains that changes require the vehicle edit page and offers to open it for authorized LTO Staff and Supervisors. On the edit page, checking or unchecking the field requires confirmation; **Save Changes** saves the confirmed selection with the vehicle. OR-only uploads and document Undo preserve the current physical plate status. Existing vehicle records start unchecked.

Uploads compare the labelled OR/CR fields against current vehicle details (or the saved identity for a standalone imported RFP). Both documents check customer, address, plate, file number, and any printed color; the CR requires engine and chassis, and the OR checks these identifiers whenever their labels are printed. A blank printed label is invalid. Names allow the receipt's surname-first order, and postcode placement/punctuation differences in the sample address are normalized. Identifiers retain exact characters and leading zeros. The filename must equal the complete uppercase customer name, optionally followed by ` OR` or ` CR` for its upload box; `.pdf`/image extensions may be lowercase.

Readable differences show the system value and the value from each affected document, with **Continue upload** and **Cancel upload** choices. Continuing accepts the files without changing vehicle fields or request snapshots. Missing, unreadable, conflicting, or otherwise invalid required details still reject the upload; the user can cancel or change the selected files. Accepted mismatches are bound to the exact file contents and current vehicle details so final import, closure, and verification can recheck the pair without silently reusing confirmation after either changes. The acceptance migration adds a nullable signature to each registration document table; it does not modify vehicle data.

Vehicle and RFP detail pages show a small **Mismatch accepted** note beside the specific affected fields. Matching fields stay unmarked, and stale or removed document acceptance does not produce a hint. The accepted-field metadata migration stores the original comparison per document; run `php artisan registration:backfill-accepted-mismatches` once after migrating an existing installation to populate hints for previously acknowledged, still-current document pairs. Page views do not run OCR.

The registration upload dialog shows a separate filename and progress bar for each selected OR/CR, including queued files in a batch. Progress follows the transferred file bytes but stays below 100% while the files are being checked and saved. Only a confirmed successful save and completed browser cleanup can show **100% · Saved**; there is no timer-based simulated progress. Browsers without upload-progress support show indeterminate bars until completion. The OR/CR pair still uploads and validates together in one request.

OR and CR plate checks use the specific vehicle's saved plate request when one exists. **Special Plate** checks the entire requested plate, ignoring whitespace while preserving all other characters. **Plate Ending** checks only the final character, including `0`; legacy requests containing a full plate use its final character. Later active linked plate requests apply only to their own vehicle, and cancelled or rejected requests are ignored. Vehicles without a usable requested target retain the normal plate check. Readable differences still require the upload confirmation above, and missing, blank or conflicting printed plates remain invalid. Acceptance is also tied to the request type and target, so editing a request requires a fresh check. Portable RFP PDFs retain the request type and target for standalone imported vehicles.

Run `php artisan test --compact tests/Feature/RegistrationDocumentVerificationTest.php tests/Feature/RegistrationDocumentVerificationWorkflowTest.php tests/Feature/RegistrationDocumentTextTest.php tests/Feature/VehicleRegistrationIdentityFieldsTest.php tests/Feature/RegistrationIdentityPdfRoundTripTest.php` for the identity verification checks.

OR/CR verification reads embedded PDF text first. Scanned PDFs and JPG/PNG uploads use local Tesseract OCR; scanned PDFs also require Poppler's `pdftoppm`. Files remain on the application server. Install both tools on the deployed host, with Tesseract's **English (`eng`) and Spanish (`spa`)** language data. Spanish recognition helps preserve Philippine place names containing `Ñ`.

With PHP GD enabled, small scans are enlarged and converted to grayscale before OCR. Uncertain engine/chassis cells are reread from their own image regions; the VIN is never substituted for the chassis. A receipt title missed on a dark background is reread from its printed title box. This follows [Tesseract's image-quality and segmentation guidance](https://tesseract-ocr.github.io/tessdoc/ImproveQuality.html). Wrapped addresses can span blank OCR lines, and block/lot abbreviations and comma-delimited postal codes are normalized while preserving house, unit and lot numbers. These improvements use only the document pixels, never entered vehicle values as recognition hints.

Set `REGISTRATION_OCR_TESSERACT` and `REGISTRATION_OCR_PDFTOPPM` to the absolute executable paths in `.env` when the executables are not on the Apache service's PATH. On Windows, quote paths and use forward slashes, for example `REGISTRATION_OCR_TESSERACT="C:/Program Files/Tesseract-OCR/tesseract.exe"`. Set `REGISTRATION_OCR_TESSDATA` if language data is outside Tesseract's default directory. Restart Apache after changing its PATH, and run `php artisan config:clear` after changing `.env`.

Portable installations can instead place Tesseract and its DLLs/data under `storage/app/private/ocr-tools/tesseract/` and Poppler's executable/DLLs under `storage/app/private/ocr-tools/poppler/bin/`; these private paths are discovered automatically. Install these tools separately on each host; they are not part of Git or Composer. Tesseract Windows builds are linked from the [Tesseract installation documentation](https://tesseract-ocr.github.io/tessdoc/Installation.html). Poppler is available from [the Poppler project](https://poppler.freedesktop.org/).

OCR defaults to three pages and a 45-second processing budget per document (`REGISTRATION_OCR_MAX_PAGES` and `REGISTRATION_OCR_TIMEOUT`). Temporary page images/text use a random private working directory and are removed after extraction, including failures. Missing OCR tools/data, unreadable scans, oversized documents, and unconfirmed field mismatches prevent verification. Upload a clear, upright scan when text cannot be recognized; the system does not guess missing values. This OCR configuration applies to registration OR/CR checks; the separate RFP form import retains its existing behavior.
