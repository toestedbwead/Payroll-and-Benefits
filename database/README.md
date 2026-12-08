# Database setup

1. Start MySQL in the XAMPP Control Panel.
2. In phpMyAdmin, create a database named `payroll_db`.
3. Import the root `payroll_db.sql` dump to create the application tables and sample data. `schema.sql` contains only the sign-in `users` table for installations that provision the application tables separately.
4. Apply applicable migrations in numeric order. The prefixes show the dependency order; this project does not automatically track which files have been imported, so mark the files you apply for each database and never replay an applied migration:

   - [ ] `001_hmo_migration.sql` — existing databases with the HMO tables from the earlier dump.
   - [ ] `002_hmo_dependents_details_migration.sql` — after 001; dependent enrollment details and payroll costs.
   - [ ] `003_hmo_dependent_plan_rate_migration.sql` — after 002; dependent premium field.
   - [ ] `004_hmo_dependent_tier_rates_migration.sql` — after 003; fixed rates by employee tier.
   - [ ] `005_hmo_enrollment_edit_migration.sql` — after 004; dependent removal tracking.
   - [ ] `006_settings_migration.sql` — persisted organization, payroll, claim-threshold, and work-location settings.
   - [ ] `007_compensation_migration.sql` — for the root dump; salary structures, merit matrices, cycles, budgets, audit logs, and employee compensation fields. Populate employee compensation values only from an authoritative source.
   - [ ] `008_compensation_workflow_migration.sql` — after 007; employee-to-grade and user-to-employee links, recommendation snapshots, and exclusions.
   - [ ] `009_department_migration.sql` — after 008; creates and backfills normalized departments and adds department IDs while retaining department-name snapshots.
   - [ ] `010_password_reset_codes_migration.sql` — adds storage for expiring, single-use password reset codes.
   - [ ] `011_role_normalization.sql` — normalizes legacy HR manager roles to admin.
   - [ ] `012_core_hr_employee_sync_migration.sql` — adds external Core HR identity and synchronization fields to employees.
   - [ ] `013_payroll_mysql_migration.sql` — after 012, MySQL payroll tables; do not apply if using PostgreSQL.
   - [ ] `013_payroll_postgresql_migration.sql` — after 012, PostgreSQL equivalent; apply instead of the MySQL migration.
   - [ ] `014_payroll_sources_mysql_migration.sql` — after 013 MySQL; configurable pay-group policies and staged external leave/overtime/claims imports.
   - [ ] `014_payroll_sources_postgresql_migration.sql` — after 013 PostgreSQL; equivalent source-import schema.
   - [ ] `015_payroll_policy_mysql_migration.sql` — after 014 MySQL; work schedules, holiday calendars, earning classifications, source conversion tracking, and taxable line amounts.
   - [ ] `015_payroll_policy_postgresql_migration.sql` — after 014 PostgreSQL; equivalent payroll policy schema.
   - [ ] `016_payroll_absence_and_holiday_types_mysql_migration.sql` — after 015 MySQL; special-working holidays and supervisor-reviewed absence flags.
   - [ ] `016_payroll_absence_and_holiday_types_postgresql_migration.sql` — after 015 PostgreSQL; equivalent absence-review schema.
   - [ ] `017_payroll_earning_type_versions_mysql_migration.sql` — after 016 MySQL; preserves existing earning classifications and adds effective-dated versions.
   - [ ] `017_payroll_earning_type_versions_postgresql_migration.sql` — after 016 PostgreSQL; equivalent earning classification history.

Opening **Settings → Payroll** after applying 017 creates Draft versions of the configured pay policy, weekday schedule, earning types, statutory tables, and supplied holiday calendars. The page also displays the built-in statutory percentages, withholding brackets, workday, overtime, holiday, and night-differential values used by draft calculations; those values are not company-approved, and saved version drafts do not alter the draft calculator. If the versioned schema is unavailable, built-in defaults remain visible read-only and the page lists the required migrations. Configure the company name and payslip address under **Settings → Organization Profile**. The 2026 PhilHealth table remains Draft until Finance attaches the applicable 2026 issuance. Holiday calendars remain Draft until their source and banking-day flags are confirmed; 2027 Eid dates are not seeded. Drafts are not company-approved. No employee salary or identity records are seeded.

Possible-absence records are candidates only. A deduction requires confirmation from the employee's separate active supervisor; unresolved candidates block the period. Earning classifications are versioned, with the old unversioned record retained as an initial history row; its effective date is inferred and must be confirmed. Approved local claims are included as non-taxable reimbursements in new draft payroll calculations; see the Claims section.

5. The project reads database settings from the root `.env` file. It defaults to local MySQL at `127.0.0.1:3307`, database `payroll_db`, user `root`, and an empty password. To use the Supabase PostgreSQL migration, set `PAYROLL_DB_DRIVER=pgsql` and fill `PAYROLL_DB_HOST`, `PAYROLL_DB_PORT`, `PAYROLL_DB_NAME`, `PAYROLL_DB_USER`, `PAYROLL_DB_PASSWORD`, and `PAYROLL_DB_SSLMODE` using the project's **Connect → Session pooler** settings. Enable PHP's `pdo_pgsql` extension in both local XAMPP and the production host. The password and `.env` must remain private; do not use the publishable/anon key as the database password.
   Password reset email uses SMTP with STARTTLS. Configure `EMAIL_SMTP_HOST`, `EMAIL_SMTP_PORT`, `EMAIL_SMTP_USER`, `EMAIL_SMTP_APP_PASSWORD`, and `EMAIL_FROM_ADDRESS`; set `EMAIL_OTP_HASH_SECRET` to a private random value of at least 32 characters. Generate one with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
6. From the project root, create the first sign-in account:

   ```powershell
   php database/create_user.php "admin@example.com" "Payroll Admin"
   ```

   Enter a password of at least 12 characters when prompted. The password input is visible in the console; use this script only in a trusted local terminal.

The script hashes the password before storing it. There is no public registration route. To disable an account, set its `is_active` value to `0` in the `users` table.

After applying `008_compensation_workflow_migration.sql`, create a manager login linked to an active employee with:

```powershell
php database/create_user.php "manager@example.com" "Team Manager" manager 12
```

Replace `12` with that manager's employee ID. The account is created with the `manager` role and can review only recommendations assigned to that employee.

`compensation_employee_seed.sql` creates a new active salary-structure and merit-matrix version, then assigns compensation inputs for the six employees in the root SQL dump. It uses the project starter amounts in the file, creates grades G1/G2/G3 for the three job tiers, and uses manager employee IDs from the dump. Re-importing creates new versions and archives the prior active structure and matrix; existing cycles retain their version references. Review the values in the SQL preview before import.

If a password was entered directly as plain text into `users.password_hash`, the next successful sign-in will replace it with a PHP password hash automatically. New accounts should be created with the CLI script above, not by inserting plain-text passwords in SQL.

To replace an existing user's password, run:

```powershell
php database/reset_password.php "admin@example.com"
```

Enter a new password of at least 12 characters when prompted. The password input is visible in the console; use this script only in a trusted local terminal.

## Compensation planning workflow

The Compensation Planning page is available to signed-in `admin`, `superadmin`, and `hr_manager` accounts. It uses the project employee table; it does not invent salary, grade, manager, regularization, or performance values. HR enters those inputs from the authoritative records on the page. Employees with missing or ineligible data are explicitly listed with an exclusion reason when recommendations are generated.

- Save a salary structure or merit matrix to create a new immutable version. Matrix bands use inclusive starts and exclusive ends; the final band must have no upper limit.
- Create a Draft cycle with active structure and matrix versions, eligibility dates, minimum rating, and a fixed or eligible-payroll-percentage budget. Optional department allocations cannot exceed the total budget.
- Set the date the approved recommendations become effective. Approved recommendations flow into payroll once the cycle is Approved, Locked, or Published; a change effective mid-cutoff is prorated by scheduled workdays across both cutoffs in that month.
- Generate or replace recommendations only while the cycle is Draft. Opening requires a positive budget, at least one eligible recommendation, and an active manager login linked to every assigned manager employee.
- Managers sign in with the `manager` role and see only their own direct reports. They can set final percentages while the cycle is Open; the page previews the salary and running team/department totals. Submission enforces the grade maximum, override-comment, completeness, and budget rules.
- HR reviews submitted rows while the cycle is Open, approving or returning them with a note. Once every recommendation is approved, HR submits the cycle for final approval and moves it forward through Approved, Locked, and Published.
- HR may top up an Open cycle's total budget; top-ups and workflow decisions are audited. Draft cycles can be edited or deleted; other cycle states cannot be edited.

## Claims

The Claims page reads the local `claims` table joined to `employees`. Signed-in `admin`, `superadmin`, and `hr_manager` users can review requests:

- The Claims and Base thresholds tabs show the reimbursement queue and the financial, timeline, documentation, and employment-standing policy baselines.
- Each row's View action opens claim context and policy pre-checks; approve, return, and reject actions are available in that detail view.
- Employment eligibility is evaluated strictly as `PASS` or `FAIL`: active full-time employees pass medical, transportation, and official business claims; part-time employees pass transportation only when within its ceiling; contractual employees fail standard claims; and inactive, unverified, or unrecognized cases fail. Contractual official business also fails because project cost-center approval is not recorded in the current schema.
- The current employee schema does not distinguish regularized from probationary full-time staff, so active `Full-time` records are treated as full-time regularized for this check. Receipt contents, exact receipt-to-request amount matching, and medical monthly accumulation still require HR verification.
- `Pending Approval` and `Returned for Revision` claims can be reviewed. Approving changes the status to `Approved`; rejecting changes it to `Rejected` and requires a note; returning for revision changes it to `Returned for Revision` and requires a note. `Approved` and `Rejected` are final states and cannot be reviewed again in the UI.

Review actions are saved transactionally. The reviewer, timestamp, decision, and optional note are appended to the existing `claims.review_notes` field, preserving earlier review entries. Receipt downloads are served through the authenticated app route and expect files under `uploads/receipts/`.

Claims are managed locally and are not imported from Core HR. Approved local claims with an expense date inside a payroll cutoff are included in a new draft as non-taxable reimbursements; they increase net pay rather than deducting wages. A saved run keeps its original input snapshot, so claims approved after its calculation are not added retroactively.

## HMO benefits workflow

The HMO page is available to signed-in `admin`, `superadmin`, and `hr_manager` accounts.

- Provider plans store annual, company-paid primary premiums and coverage details. Plan tiers must match an employee's `job_tier`.
- Enrollment is limited to employees marked `Active` and `Full-time`, with no current active enrollment. The employee table does not distinguish regularized from probationary employees, so active full-time employees are treated as regularized until that source data is added.
- Up to two dependents can be attached to an enrollment. The HR enrollment form records dependent name, age, relationship, sex, civil status, and a required birth-certificate upload. It enforces spouse, children youngest-to-oldest, then parent ordering; a parent is accepted only for plans that allow parents and when age 65 or younger.
- Dependent monthly rates are fixed by employee tier: ₱1,000 for Entry-Level, ₱1,500 for Supervisory, and ₱2,500 for Executive, per dependent. The plan tier determines the rate automatically; HR cannot override it on the plan or enrollment form. Dependents are always 100% employee-paid through payroll. The primary employee premium is company-funded. Queue generation is repeatable and creates at most one deduction per dependent and payroll month.
- Enrollment rows provide a View action for a detail/edit modal. Editing preserves audit and payroll history; removing a dependent deactivates the coverage record and voids their still-queued current/future deductions rather than deleting payroll-referenced data. Enrollment termination is permanent and is only available from the detail modal.
- Payroll deductions move from `Queued` to `Exported` to `Processed`. The CSV download is a snapshot; marking a queue exported/processed is a separate audited action.
- Annual company premium costs are estimated from the primary plan premium by covered calendar months. Employee-paid dependent premiums are excluded. The database does not contain provider visits, illness events, or insurer utilization reports, so clinical utilization reporting must be supplied by the HMO provider.
- Plan edits, enrollments, terminations, and payroll queue actions are recorded in `hmo_audit_logs`. Existing queue records prevent deletion of their enrollment/dependent records so payroll history remains available. Birth certificates are stored with randomized names, access is restricted to HR roles through the authenticated route, and direct Apache access is denied by `.htaccess`.

## Payroll foundation

The payroll migration creates effective-dated pay terms, statutory rate versions, payroll periods and runs, immutable employee result snapshots, itemized lines, adjustments, payment tracking, payslip snapshots, approvals, audit records, and attendance imports. It deliberately does not seed active statutory rates. Finance-approved rules must include an effective date and official issuance reference before a run can use them.

Payroll Management supports a draft-only semi-monthly calculation by month and cutoff. Periods are labeled First cutoff, Second cutoff, or Monthly alongside their month and date range. Employees are paid monthly, with half of the monthly base salary assigned to each cutoff when salary is unchanged or changes on a cutoff boundary. Approved compensation recommendations flow into payroll when their recommendation is Approved and their cycle is Approved, Locked, or Published. For an effective date inside either cutoff, basic pay for both cutoffs in that month is prorated by scheduled workdays; dated attendance, overtime, absence, and unpaid-leave calculations use the salary effective on each date. When a change is mid-cutoff, statutory contribution bases use the workday-weighted monthly salary for that month. Drafts otherwise use approved pay terms or the employee's current salary. They use the built-in development policy defaults. Attendance counts are displayed; recorded late minutes and undertime (scheduled minutes less worked minutes and separately recorded lateness) are deducted without double-counting. Absences are deducted only after a separate supervisor confirms a potential-absence flag; missing attendance alone does not establish an unpaid absence. Scheduled holiday premiums and night differential are also calculated. Approved local claims in the cutoff are reimbursed once without requiring a receipt attachment. Active dependent HMO premiums are shown as employee deductions and split between the two cutoffs; queued entries are used, while exported, processed, or voided entries are not deducted again. The primary HMO premium remains company-paid. Selecting an employee opens a draft payslip preview with itemized earnings, approved claims, statutory contributions, tax, and HMO deductions, plus the configured company name and address. Saved runs are snapshots; payroll managers can refresh a calculated draft only while no payment or payslip records exist. Refreshing rereads the latest approved payroll inputs and replaces the old draft results. Successful action notices disappear automatically; dialogs that require a user decision remain in place. This calculation does not approve or pay a run or release payslips. The production readiness requirements above remain in force for official payroll.

Core HR employee synchronization uses `CORE_HR_API_URL` and `CORE_HR_API_KEY` from `.env`. The URL defaults to the configured Core HR employee endpoint; the API key is required and is sent in the `X-API-KEY` header. Keep the key private.

Leave and overtime imports use `PAYROLL_LEAVE_API_URL` and `PAYROLL_OVERTIME_API_URL` and the same Core HR key via `X-API-KEY`. The Windows Scheduled Task `PayrollBenefits-Payroll-AutoSync` runs `scripts/sync_payroll_sources.php` for attendance, leave, and overtime when enabled. The task is currently disabled while payroll workflows are being tested locally. Claims are excluded from this script and are managed in the local `claims` table. Never put API credentials in code or URLs. Imported records are versioned and staged; they do not become deductions or additions until an approved payroll policy maps the source types.

When enabled, attendance sync runs daily at 1:05 a.m. through `PayrollBenefits-Payroll-AutoSync`, which runs the attendance, leave, and overtime source feeds and prevents overlapping runs. Employee-specific attendance, leave, and overtime appear in the Users employee activity view; organization-wide review is in Payroll Management. The attendance importer uses the API's `action=list&from=YYYY-MM-DD&to=YYYY-MM-DD` route and sends `X-API-KEY` from `PAYROLL_ATTENDANCE_API_KEY`; add this key to the private root `.env` file and do not put it in the URL or source code. `PAYROLL_ATTENDANCE_API_URL` may override the default endpoint. The importer validates the returned dates and count, upserts by source record ID, and maps employees only by Core HR `employee_code`. It stores unmatched codes for review and does not infer absences from missing records. The API has no pagination, `updated_since` filter, or deletion/change events, so each requested period is fetched in full and its source must preserve/update record IDs for corrections. Install and enable the scheduled task on any other server where automatic attendance sync is required.

The attendance endpoint supplies decimal `hours_worked`, overtime hours, late minutes, status, and timestamps, but no work schedule, expected shifts, holiday/night classifications, or absence rows. The draft calculator uses its configured weekday schedule and hours per day to calculate undertime; possible absences must be reviewed separately. The calculation engine also expects normalized earnings, reimbursements, deductions, monthly contribution bases, and rate tables.

The external payslip endpoint is `index.php?page=payroll_api&action=payslips` or `index.php?page=payroll_api&action=payslip&id=<payslip-id>`. It accepts a Bearer JWT signed with RS256 and requires `iss`, `aud`, `iat`, `exp`, and `employee_code` claims. Tokens may be valid for no more than ten minutes. Configure `PAYROLL_PAYSLIP_JWT_ISSUER`, `PAYROLL_PAYSLIP_JWT_AUDIENCE`, and `PAYROLL_PAYSLIP_JWT_PUBLIC_KEY` in `.env`; keep the signing private key in the identity system only. The API returns only paid, released payslips for the signed token's employee code and audits successful reads.
