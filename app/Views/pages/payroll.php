<?php
require_once __DIR__ . '/../partials/view_guard.php';
preventDirectViewAccess(__FILE__);
$pageData = is_array($payrollPageData ?? null) ? $payrollPageData : [];
$escape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$formatMoney = static fn (mixed $value): string => '₱' . number_format((float) $value, 2);
$formatDate = static function (mixed $value) use ($escape): string {
    $dateText = (string) $value;
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $dateText);
    return $date !== false && $date->format('Y-m-d') === $dateText
        ? $escape($date->format('M j, Y'))
        : $escape($dateText);
};
$formatPeriod = static function (mixed $periodStart, mixed $periodEnd) use ($escape): string {
    $startText = (string) $periodStart;
    $endText = (string) $periodEnd;
    $start = DateTimeImmutable::createFromFormat('!Y-m-d', $startText);
    $end = DateTimeImmutable::createFromFormat('!Y-m-d', $endText);
    if ($start === false || $end === false
        || $start->format('Y-m-d') !== $startText
        || $end->format('Y-m-d') !== $endText
    ) {
        return $escape($startText . ' – ' . $endText);
    }

    $sameMonth = $start->format('Y-m') === $end->format('Y-m');
    $startDay = (int) $start->format('j');
    $endDay = (int) $end->format('j');
    $label = $startDay === 1 && $endDay === 15 && $sameMonth
        ? 'First cutoff'
        : ($startDay === 16 && $endDay === (int) $end->format('t') && $sameMonth
            ? 'Second cutoff'
            : ($startDay === 1 && $endDay === (int) $end->format('t') && $sameMonth
                ? 'Monthly'
                : 'Pay period'));
    $range = $sameMonth
        ? $start->format('F j') . '–' . $end->format('j, Y')
        : $start->format('M j, Y') . '–' . $end->format('M j, Y');

    return $escape($label . ' · ' . $range);
};
$isEmployee = ($pageData['isEmployee'] ?? false) === true;
$flash = is_array($pageData['flash'] ?? null) ? $pageData['flash'] : null;
$runs = is_array($pageData['runs'] ?? null) ? $pageData['runs'] : [];
$runDetail = is_array($pageData['runDetail'] ?? null) ? $pageData['runDetail'] : null;
$runEmployees = is_array($runDetail['employees'] ?? null) ? $runDetail['employees'] : [];
$canCalculate = ($pageData['canCalculate'] ?? false) === true;
$organization = is_array($pageData['organization'] ?? null) ? $pageData['organization'] : [];
$companyName = trim((string) ($organization['name'] ?? '')) ?: 'Priority Handling Inc';
$companyAddressParts = [
    trim((string) ($organization['address'] ?? '')),
    implode(', ', array_filter([
        trim((string) ($organization['city'] ?? '')),
        trim((string) ($organization['province'] ?? '')),
    ], static fn (string $part): bool => $part !== '')),
    trim((string) ($organization['postal_code'] ?? '')),
    trim((string) ($organization['business_location'] ?? '')),
];
$companyAddress = implode(', ', array_filter($companyAddressParts, static fn (string $part): bool => $part !== ''));
$companyTaxId = trim((string) ($organization['tax_id'] ?? ''));
$payslipDataByResultId = [];
foreach ($runEmployees as $employeeResult) {
    $resultId = (int) ($employeeResult['id'] ?? 0);
    $lineGroups = [
        'earnings' => [],
        'claims' => [],
        'contributions' => [],
        'taxes' => [],
        'deductions' => [],
        'employerContributions' => [],
    ];
    foreach (($employeeResult['lines'] ?? []) as $line) {
        if (!is_array($line)) {
            continue;
        }
        $group = match ($line['item_type'] ?? '') {
            'Earning' => 'earnings',
            'Reimbursement' => 'claims',
            'Contribution' => 'contributions',
            'Tax' => 'taxes',
            'Deduction' => 'deductions',
            'Employer Contribution' => 'employerContributions',
            default => null,
        };
        if ($group !== null) {
            $lineGroups[$group][] = $line;
        }
    }
    if ($lineGroups['claims'] === [] && (float) ($employeeResult['reimbursements'] ?? 0) > 0) {
        $lineGroups['claims'][] = [
            'item_type' => 'Reimbursement',
            'item_code' => 'BUSINESS_REIMBURSEMENT',
            'description' => 'Approved claims / reimbursements',
            'amount' => $employeeResult['reimbursements'],
            'source_type' => 'Claim',
        ];
    }
    $lineTotals = [];
    foreach ($lineGroups as $group => $lines) {
        $lineTotals[$group] = array_sum(array_map(
            static fn (array $line): float => (float) ($line['amount'] ?? 0),
            $lines
        ));
    }
    $payslipDataByResultId[$resultId] = [
        'line_groups' => $lineGroups,
        'line_totals' => $lineTotals,
        'deduction_total' => (float) ($employeeResult['employee_contributions'] ?? 0)
            + (float) ($employeeResult['withholding_tax'] ?? 0)
            + (float) ($employeeResult['other_deductions'] ?? 0),
    ];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title><?= $isEmployee ? 'My Payslips' : 'Payroll Management' ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100 font-sans antialiased">
    <div class="flex h-screen flex-col overflow-hidden">
        <?php require __DIR__ . '/../partials/workspace_header.php'; ?>
        <div class="flex min-h-0 flex-1 overflow-hidden">
            <?php require __DIR__ . '/../partials/sidebar.php'; ?>
            <main class="flex min-w-0 flex-1 flex-col overflow-hidden">
                <div class="flex-1 space-y-6 overflow-y-auto p-5 sm:p-8">
                    <header>
                        <h2 class="text-2xl font-bold text-gray-900"><?= $isEmployee ? 'My Payslips' : 'Payroll Management' ?></h2>
                        <p class="mt-1 text-sm text-gray-500">
                            <?= $isEmployee
                                ? 'View payslips released after payment has been confirmed.'
                                : 'Calculate a cutoff draft and review each employee’s itemized payroll preview.' ?>
                        </p>
                    </header>

                    <?php if ($flash !== null): ?>
                        <?php $notice = $flash; require __DIR__ . '/../partials/flash_notice.php'; ?>
                    <?php endif; ?>

                    <?php if (($pageData['migrationRequired'] ?? false) === true): ?>
                        <section class="rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">
                            <h3 class="font-semibold">Payroll database setup required</h3>
                            <p class="mt-1">Apply the driver-specific <code>013_payroll_*</code> migration, followed by <code>014_payroll_sources_*</code>, before using payroll imports.</p>
                        </section>
                    <?php elseif (($pageData['loadError'] ?? false) === true): ?>
                        <section role="alert" class="rounded-xl border border-rose-200 bg-rose-50 p-5 text-sm text-rose-800">
                            Payroll data could not be loaded. Check the database configuration and try again.
                        </section>
                    <?php elseif ($isEmployee): ?>
                        <?php $payslips = is_array($pageData['payslips'] ?? null) ? $pageData['payslips'] : []; ?>
                        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                            <div class="border-b border-gray-100 px-5 py-4 sm:px-7">
                                <h3 class="text-lg font-semibold text-gray-900">Released payslips</h3>
                                <p class="mt-1 text-sm text-gray-500"><?= count($payslips) ?> payslip<?= count($payslips) === 1 ? '' : 's' ?> available</p>
                            </div>
                            <?php if ($payslips === []): ?>
                                <p class="px-5 py-8 text-sm text-gray-500 sm:px-7">No paid and released payslips are available yet.</p>
                            <?php else: ?>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full divide-y divide-gray-100 text-sm">
                                        <thead class="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                                            <tr>
                                                <th class="px-5 py-3 font-semibold">Pay period</th>
                                                <th class="px-5 py-3 font-semibold">Pay date</th>
                                                <th class="px-5 py-3 font-semibold">Gross</th>
                                                <th class="px-5 py-3 font-semibold">Deductions</th>
                                                <th class="px-5 py-3 font-semibold">Net pay</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <?php foreach ($payslips as $payslip): ?>
                                                <tr>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700">
                                                        <?= $formatPeriod($payslip['period_start'] ?? '', $payslip['period_end'] ?? '') ?>
                                                    </td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700"><?= $formatDate($payslip['pay_date'] ?? '') ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700">₱<?= $escape($payslip['gross_pay']) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700">₱<?= $escape($payslip['total_deductions']) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 font-semibold text-gray-900">₱<?= $escape($payslip['net_pay']) ?></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php else: ?>
                        <?php if ($canCalculate): ?>
                        <section id="new-run" class="rounded-2xl border border-gray-200 bg-white p-5 shadow-sm sm:p-7">
                            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                                <div>
                                    <h3 class="text-lg font-semibold text-gray-900">Calculate a payroll cutoff</h3>
                                    <p class="mt-1 text-sm text-gray-500">Draft only. Approved claims and active dependent HMO deductions appear in the employee preview.</p>
                                    <p class="mt-2 max-w-3xl text-xs leading-5 text-gray-500">All employees are paid monthly, with basic pay split between cutoffs. Supervisor-confirmed unpaid absences, late minutes, and undertime from recorded hours are deducted; missing attendance alone is not treated as an absence.</p>
                                </div>
                                <form method="post" action="index.php?page=payroll" class="grid gap-3 sm:grid-cols-[minmax(150px,1fr)_minmax(190px,1fr)_auto] sm:items-end">
                                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token'] ?? '') ?>">
                                    <input type="hidden" name="action" value="calculate_draft">
                                    <label class="text-sm font-medium text-gray-700">
                                        Payroll month
                                        <input type="month" name="payroll_month" required value="<?= $escape($pageData['suggestedMonth'] ?? date('Y-m')) ?>" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                                    </label>
                                    <label class="text-sm font-medium text-gray-700">
                                        Cutoff
                                        <select name="cutoff" required class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm">
                                            <option value="1">First cutoff · 1–15</option>
                                            <option value="2">Second cutoff · 16–end of month</option>
                                        </select>
                                    </label>
                                    <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-blue-700 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2">Calculate draft</button>
                                </form>
                            </div>
                        </section>
                        <?php endif; ?>

                        <?php if ($runDetail !== null): ?>
                            <?php $runTotals = is_array($runDetail['totals_snapshot'] ?? null) ? $runDetail['totals_snapshot'] : []; ?>
                            <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                                <div class="flex flex-col gap-4 border-b border-gray-100 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-7">
                                    <div>
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="text-lg font-semibold text-gray-900">Payroll results</h3>
                                            <span class="rounded-full bg-blue-100 px-2.5 py-1 text-xs font-semibold text-blue-800"><?= $escape($runDetail['status']) ?> · Draft</span>
                                        </div>
                                        <p class="mt-1 text-sm text-gray-500"><?= $formatPeriod($runDetail['period_start'] ?? '', $runDetail['period_end'] ?? '') ?> · Pay date <?= $formatDate($runDetail['pay_date'] ?? '') ?></p>
                                    </div>
                                    <div class="flex flex-wrap items-center gap-3">
                                        <?php if ($canCalculate && ($runDetail['can_recalculate'] ?? false)): ?>
                                            <form method="post" action="index.php?page=payroll">
                                                <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token'] ?? '') ?>">
                                                <input type="hidden" name="action" value="recalculate_draft">
                                                <input type="hidden" name="run_id" value="<?= (int) $runDetail['id'] ?>">
                                                <button type="submit" class="rounded-lg border border-blue-200 px-3 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-50">Refresh draft</button>
                                            </form>
                                        <?php endif; ?>
                                        <a href="index.php?page=payroll" class="text-sm font-semibold text-blue-700 hover:text-blue-900">Back to payroll</a>
                                    </div>
                                </div>

                                <div class="grid gap-3 border-b border-gray-100 p-5 sm:grid-cols-3 sm:px-7">
                                    <div class="rounded-xl bg-gray-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-gray-500">Gross pay</p><p class="mt-1 text-lg font-semibold text-gray-900"><?= $formatMoney($runTotals['gross_pay'] ?? 0) ?></p></div>
                                    <div class="rounded-xl bg-gray-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-gray-500">Total deductions</p><p class="mt-1 text-lg font-semibold text-rose-700"><?= $formatMoney((float) ($runTotals['employee_contributions'] ?? 0) + (float) ($runTotals['withholding_tax'] ?? 0) + (float) ($runTotals['other_deductions'] ?? 0)) ?></p></div>
                                    <div class="rounded-xl bg-gray-50 p-4"><p class="text-xs font-medium uppercase tracking-wide text-gray-500">Net pay</p><p class="mt-1 text-lg font-semibold text-emerald-700"><?= $formatMoney($runTotals['net_pay'] ?? 0) ?></p></div>
                                </div>

                                <section>
                                    <div class="px-5 pb-3 pt-5 sm:px-7">
                                        <h4 class="text-sm font-semibold text-gray-900">Employees <span class="ml-1 font-normal text-gray-500"><?= count($runEmployees) ?></span></h4>
                                        <p class="mt-1 text-xs text-gray-500">Select a name to review approved claims and every deduction in the draft payslip.</p>
                                    </div>
                                    <div class="overflow-x-auto">
                                        <table class="min-w-full divide-y divide-gray-100 text-sm">
                                            <thead class="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                                                <tr>
                                                    <th class="px-5 py-3 font-semibold">Employee</th>
                                                    <th class="px-5 py-3 text-right font-semibold">Gross pay</th>
                                                    <th class="px-5 py-3 text-right font-semibold">Approved claims</th>
                                                    <th class="px-5 py-3 text-right font-semibold">HMO deduction</th>
                                                    <th class="px-5 py-3 text-right font-semibold">Total deductions</th>
                                                    <th class="px-5 py-3 text-right font-semibold">Net pay</th>
                                                </tr>
                                            </thead>
                                            <tbody class="divide-y divide-gray-100">
                                                <?php foreach ($runEmployees as $employeeResult): ?>
                                                    <?php
                                                        $snapshot = is_array($employeeResult['snapshot'] ?? null) ? $employeeResult['snapshot'] : [];
                                                        $resultId = (int) $employeeResult['id'];
                                                        $payslipData = $payslipDataByResultId[$resultId] ?? ['line_groups' => ['deductions' => []], 'line_totals' => ['claims' => 0], 'deduction_total' => 0];
                                                        $hmoAmount = array_sum(array_map(
                                                            static fn (array $line): float => ($line['item_code'] ?? '') === 'HMO_DEPENDENT'
                                                                ? (float) ($line['amount'] ?? 0)
                                                                : 0.0,
                                                            $payslipData['line_groups']['deductions'] ?? []
                                                        ));
                                                    ?>
                                                    <tr>
                                                        <td class="px-5 py-4">
                                                            <button type="button" data-payslip-employee="<?= $resultId ?>" aria-haspopup="dialog" aria-controls="payrollPayslipModal" class="text-left font-semibold text-gray-900 hover:text-blue-700 focus:outline-none focus:underline"><?= $escape($snapshot['name'] ?? $employeeResult['employee_name_snapshot']) ?></button>
                                                            <div class="mt-1 text-xs text-gray-500"><?= $escape($snapshot['employee_code'] ?? $employeeResult['employee_code_snapshot']) ?> · <?= $escape($snapshot['department'] ?? '') ?></div>
                                                        </td>
                                                        <td class="whitespace-nowrap px-5 py-4 text-right text-gray-700"><?= $formatMoney($employeeResult['gross_pay']) ?></td>
                                                        <td class="whitespace-nowrap px-5 py-4 text-right text-emerald-700"><?= $formatMoney($payslipData['line_totals']['claims'] ?? $employeeResult['reimbursements']) ?></td>
                                                        <td class="whitespace-nowrap px-5 py-4 text-right text-rose-700"><?= $formatMoney($hmoAmount) ?></td>
                                                        <td class="whitespace-nowrap px-5 py-4 text-right text-rose-700"><?= $formatMoney($payslipData['deduction_total'] ?? 0) ?></td>
                                                        <td class="whitespace-nowrap px-5 py-4 text-right font-semibold text-gray-900"><?= $formatMoney($employeeResult['net_pay']) ?></td>
                                                    </tr>
                                                <?php endforeach; ?>
                                                <?php if ($runEmployees === []): ?><tr><td colspan="6" class="px-5 py-8 text-center text-sm text-gray-500">This run has no saved employee results.</td></tr><?php endif; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </section>

                                <?php foreach ($runEmployees as $employeeResult): ?>
                                    <?php
                                        $snapshot = is_array($employeeResult['snapshot'] ?? null) ? $employeeResult['snapshot'] : [];
                                        $resultId = (int) $employeeResult['id'];
                                        $payslipData = $payslipDataByResultId[$resultId] ?? ['line_groups' => [], 'line_totals' => [], 'deduction_total' => 0];
                                        $lineGroups = $payslipData['line_groups'];
                                    ?>
                                    <template id="payslip-template-<?= $resultId ?>">
                                        <article class="overflow-hidden rounded-xl border border-slate-200 bg-white text-slate-900">
                                            <header class="flex flex-col gap-4 border-b border-slate-200 bg-slate-50 p-5 sm:flex-row sm:items-start sm:justify-between sm:px-7">
                                                <div class="flex min-w-0 items-center gap-3">
                                                    <img src="public/assets/priority-handling-mark.png" alt="" class="h-12 w-12 shrink-0 object-contain">
                                                    <div>
                                                        <h4 class="text-sm font-extrabold uppercase tracking-wide text-slate-900"><?= $escape($companyName) ?></h4>
                                                        <?php if ($companyAddress !== ''): ?><p class="mt-1 text-xs text-slate-600"><?= $escape($companyAddress) ?></p><?php endif; ?>
                                                        <?php if ($companyTaxId !== ''): ?><p class="mt-1 text-[11px] text-slate-500">TIN: <?= $escape($companyTaxId) ?></p><?php endif; ?>
                                                        <p class="mt-1 text-[11px] text-slate-500">Payroll &amp; Benefits</p>
                                                    </div>
                                                </div>
                                                <div class="sm:text-right">
                                                    <span class="inline-flex rounded-full border border-amber-300 bg-amber-50 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wider text-amber-800">Draft · Not official</span>
                                                    <p class="mt-2 text-xs font-semibold text-slate-700">Pay period</p>
                                                    <p class="text-sm font-bold text-slate-900"><?= $formatPeriod($runDetail['period_start'] ?? '', $runDetail['period_end'] ?? '') ?></p>
                                                    <p class="mt-1 text-xs text-slate-600">Pay date: <?= $formatDate($runDetail['pay_date'] ?? '') ?></p>
                                                </div>
                                            </header>

                                            <section class="grid gap-px border-b border-slate-200 bg-slate-200 sm:grid-cols-3">
                                                <div class="bg-white p-4 sm:px-6">
                                                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Employee</p>
                                                    <p class="mt-1 text-sm font-bold text-slate-900"><?= $escape($snapshot['name'] ?? $employeeResult['employee_name_snapshot']) ?></p>
                                                    <p class="mt-1 text-xs text-slate-600"><?= $escape($snapshot['employee_code'] ?? $employeeResult['employee_code_snapshot']) ?></p>
                                                </div>
                                                <div class="bg-white p-4 sm:px-6">
                                                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Department</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-800"><?= $escape($snapshot['department'] ?? '—') ?></p>
                                                    <p class="mt-1 text-xs text-slate-600"><?= (int) ($snapshot['days_worked'] ?? 0) ?> attendance days</p>
                                                </div>
                                                <div class="bg-white p-4 sm:px-6">
                                                    <p class="text-[10px] font-bold uppercase tracking-wider text-slate-500">Monthly salary basis</p>
                                                    <p class="mt-1 text-sm font-semibold text-slate-800"><?= $formatMoney($snapshot['monthly_base_salary'] ?? 0) ?></p>
                                                    <p class="mt-1 truncate text-xs text-slate-600" title="<?= $escape($snapshot['salary_source'] ?? 'Draft salary basis') ?>"><?= $escape($snapshot['salary_source'] ?? 'Draft salary basis') ?></p>
                                                </div>
                                            </section>

                                            <div class="grid gap-4 p-4 sm:grid-cols-2 sm:p-6">
                                                <section class="overflow-hidden rounded-lg border border-emerald-200">
                                                    <div class="flex items-center justify-between bg-emerald-50 px-4 py-3">
                                                        <h5 class="text-xs font-bold uppercase tracking-wide text-emerald-900">Itemized earnings</h5>
                                                        <span class="text-[10px] font-semibold uppercase tracking-wide text-emerald-800">PHP</span>
                                                    </div>
                                                    <div class="divide-y divide-slate-100 px-4">
                                                        <?php foreach ($lineGroups['earnings'] ?? [] as $line): ?>
                                                            <div class="flex items-start justify-between gap-3 py-3 text-xs">
                                                                <span class="min-w-0 text-slate-700"><?= $escape($line['description'] ?? 'Earning') ?></span>
                                                                <span class="shrink-0 font-semibold text-slate-900"><?= $formatMoney($line['amount'] ?? 0) ?></span>
                                                            </div>
                                                        <?php endforeach; ?>
                                                        <?php if (($lineGroups['earnings'] ?? []) === []): ?><p class="py-3 text-xs text-slate-500">No earning details were saved.</p><?php endif; ?>
                                                    </div>
                                                    <div class="flex justify-between border-t border-slate-200 bg-slate-50 px-4 py-3 text-xs font-bold">
                                                        <span class="text-slate-700">Gross pay</span>
                                                        <span class="text-slate-900"><?= $formatMoney($employeeResult['gross_pay']) ?></span>
                                                    </div>

                                                    <div class="border-t border-slate-200 px-4 py-3">
                                                        <div class="flex items-center justify-between gap-3">
                                                            <h6 class="text-[11px] font-bold uppercase tracking-wide text-emerald-900">Approved claims / reimbursements</h6>
                                                            <span class="shrink-0 text-xs font-bold text-emerald-800"><?= $formatMoney($payslipData['line_totals']['claims'] ?? $employeeResult['reimbursements']) ?></span>
                                                        </div>
                                                        <?php if (($lineGroups['claims'] ?? []) !== []): ?>
                                                            <div class="mt-1 divide-y divide-emerald-100">
                                                                <?php foreach ($lineGroups['claims'] as $line): ?>
                                                                    <div class="flex items-start justify-between gap-3 py-2 text-xs">
                                                                        <span class="min-w-0 text-slate-700"><?= $escape($line['description'] ?? 'Approved claim') ?></span>
                                                                        <span class="shrink-0 font-semibold text-emerald-800"><?= $formatMoney($line['amount'] ?? 0) ?></span>
                                                                    </div>
                                                                <?php endforeach; ?>
                                                            </div>
                                                        <?php else: ?>
                                                            <p class="mt-1 text-[11px] leading-4 text-slate-500">No approved claims were included in this saved run. Runs keep the inputs from when they were calculated.</p>
                                                        <?php endif; ?>
                                                    </div>
                                                </section>

                                                <section class="overflow-hidden rounded-lg border border-rose-200">
                                                    <div class="flex items-center justify-between bg-rose-50 px-4 py-3">
                                                        <h5 class="text-xs font-bold uppercase tracking-wide text-rose-900">Statutory &amp; other deductions</h5>
                                                        <span class="text-[10px] font-semibold uppercase tracking-wide text-rose-800">PHP</span>
                                                    </div>
                                                    <div class="divide-y divide-slate-100 px-4">
                                                        <?php foreach (array_merge($lineGroups['contributions'] ?? [], $lineGroups['taxes'] ?? [], $lineGroups['deductions'] ?? []) as $line): ?>
                                                            <div class="flex items-start justify-between gap-3 py-3 text-xs">
                                                                <span class="min-w-0 text-slate-700">
                                                                    <?= $escape($line['description'] ?? 'Deduction') ?>
                                                                    <?php if (($line['item_code'] ?? '') === 'HMO_DEPENDENT'): ?><span class="mt-0.5 block text-[10px] text-slate-500">HMO dependent premium</span><?php endif; ?>
                                                                </span>
                                                                <span class="shrink-0 font-semibold text-rose-700">−<?= $formatMoney($line['amount'] ?? 0) ?></span>
                                                            </div>
                                                        <?php endforeach; ?>
                                                        <?php if (($lineGroups['contributions'] ?? []) === [] && ($lineGroups['taxes'] ?? []) === [] && ($lineGroups['deductions'] ?? []) === []): ?>
                                                            <p class="py-3 text-xs text-slate-500">No employee deductions were saved.</p>
                                                        <?php endif; ?>
                                                    </div>
                                                    <div class="flex justify-between border-t border-slate-200 bg-slate-50 px-4 py-3 text-xs font-bold">
                                                        <span class="text-slate-700">Total deductions</span>
                                                        <span class="text-rose-800"><?= $formatMoney($payslipData['deduction_total'] ?? 0) ?></span>
                                                    </div>
                                                    <?php if (($lineGroups['employerContributions'] ?? []) !== []): ?>
                                                        <div class="flex justify-between gap-3 border-t border-slate-200 px-4 py-2 text-[10px] text-slate-500">
                                                            <span>Employer-paid contributions (not deducted)</span>
                                                            <span class="shrink-0 font-semibold"><?= $formatMoney($payslipData['line_totals']['employerContributions'] ?? 0) ?></span>
                                                        </div>
                                                    <?php endif; ?>
                                                </section>
                                            </div>

                                            <footer class="mx-4 mb-4 flex flex-col gap-2 rounded-lg bg-slate-900 px-5 py-4 text-white sm:mx-6 sm:mb-6 sm:flex-row sm:items-center sm:justify-between">
                                                <div>
                                                    <p class="text-[10px] font-bold uppercase tracking-widest text-slate-300">Net pay</p>
                                                    <p class="mt-1 text-[11px] text-slate-300">Gross pay + approved claims − employee deductions</p>
                                                </div>
                                                <p class="text-2xl font-bold"><?= $formatMoney($employeeResult['net_pay']) ?></p>
                                            </footer>
                                            <p class="px-5 pb-4 text-center text-[10px] text-slate-500">Draft calculation only — this is not an approved or released payslip.</p>
                                        </article>
                                    </template>
                                <?php endforeach; ?>

                                <dialog id="payrollPayslipModal" aria-labelledby="payrollPayslipModalTitle" class="m-auto max-h-[92vh] w-[min(1000px,96vw)] max-w-none overflow-hidden rounded-xl border border-slate-200 bg-white p-0 shadow-2xl backdrop:bg-slate-950/50">
                                    <div class="flex items-center justify-between border-b border-gray-200 bg-white px-4 py-3 sm:px-6">
                                        <div>
                                            <h3 id="payrollPayslipModalTitle" class="text-sm font-semibold text-gray-900">Employee payslip preview</h3>
                                            <p class="mt-0.5 text-xs text-gray-500">Draft calculation details</p>
                                        </div>
                                        <button id="closePayrollPayslipModal" type="button" aria-label="Close payslip" class="rounded-lg p-2 text-gray-500 hover:bg-gray-100"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
                                    </div>
                                    <div id="payrollPayslipModalBody" class="max-h-[calc(92vh-64px)] overflow-y-auto p-3 sm:p-5"></div>
                                </dialog>
                            </section>
                        <?php endif; ?>

                        <section class="overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm">
                            <div class="flex items-center justify-between border-b border-gray-100 px-5 py-4 sm:px-7">
                                <div>
                                    <h3 class="text-lg font-semibold text-gray-900">Recent payroll runs</h3>
                                    <p class="mt-1 text-sm text-gray-500"><?= count($runs) ?> run<?= count($runs) === 1 ? '' : 's' ?> saved</p>
                                </div>
                            </div>
                            <?php if ($runs === []): ?>
                                <p class="px-5 py-8 text-sm text-gray-500 sm:px-7">No payroll calculations have been saved yet.</p>
                            <?php else: ?>
                                <div class="overflow-x-auto">
                                    <table class="min-w-full divide-y divide-gray-100 text-sm">
                                        <thead class="bg-gray-50 text-left text-xs uppercase tracking-wide text-gray-500">
                                            <tr>
                                                <th class="px-5 py-3 font-semibold">Payroll period</th>
                                                <th class="px-5 py-3 font-semibold">Pay date</th>
                                                <th class="px-5 py-3 font-semibold">Employees</th>
                                                <th class="px-5 py-3 font-semibold">Status</th>
                                                <th class="px-5 py-3 font-semibold"></th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100">
                                            <?php foreach ($runs as $run): ?>
                                                <tr>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700"><?= $formatPeriod($run['period_start'] ?? '', $run['period_end'] ?? '') ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700"><?= $formatDate($run['pay_date'] ?? '') ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700"><?= (int) $run['employee_count'] ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-gray-700"><?= $escape($run['status']) ?></td>
                                                    <td class="whitespace-nowrap px-5 py-4 text-right"><a class="font-semibold text-blue-700 hover:text-blue-900" href="index.php?page=payroll&amp;run_id=<?= (int) $run['id'] ?>">View run</a></td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            <?php endif; ?>
                        </section>
                    <?php endif; ?>
                </div>
            </main>
        </div>
    </div>
    <?php if (!$isEmployee): ?>
        <script>
            const payslipModal = document.getElementById('payrollPayslipModal');
            const payslipModalBody = document.getElementById('payrollPayslipModalBody');
            const closePayslipModal = document.getElementById('closePayrollPayslipModal');
            document.querySelectorAll('[data-payslip-employee]').forEach(function (button) {
                button.addEventListener('click', function () {
                    if (!payslipModal || !payslipModalBody) {
                        console.error('Payroll payslip modal is unavailable.');
                        return;
                    }
                    const template = document.getElementById('payslip-template-' + button.dataset.payslipEmployee);
                    if (!(template instanceof HTMLTemplateElement)) {
                        console.error('The selected employee payslip could not be found.');
                        return;
                    }
                    payslipModalBody.replaceChildren(template.content.cloneNode(true));
                    payslipModal.showModal();
                });
            });
            if (payslipModal && closePayslipModal && payslipModalBody) {
                closePayslipModal.addEventListener('click', function () {
                    payslipModal.close();
                });
                payslipModal.addEventListener('click', function (event) {
                    if (event.target === payslipModal) {
                        payslipModal.close();
                    }
                });
                payslipModal.addEventListener('close', function () {
                    payslipModalBody.replaceChildren();
                });
            }
        </script>
    <?php endif; ?>
    <?php require __DIR__ . '/../partials/workspace_scripts.php'; ?>
</body>
</html>