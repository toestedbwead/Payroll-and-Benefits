<?php

require_once __DIR__ . '/../config/database.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$connection = getDatabaseConnection();
$arguments = array_slice($argv, 1);
if ($arguments !== [] && $arguments !== ['--additional']) {
    throw new InvalidArgumentException('Usage: php database/seed_local_claims_demo.php [--additional]');
}

$additionalBatch = $arguments === ['--additional'];
$seedMarker = $additionalBatch
    ? 'DEMO SEED - LOCAL CLAIM TEST EXTRA'
    : 'DEMO SEED - LOCAL CLAIM TEST';
$existing = $connection->prepare(
    'SELECT COUNT(*) FROM claims WHERE review_notes LIKE :marker'
);
$existing->execute(['marker' => '%' . $seedMarker . ':%']);
if ((int) $existing->fetchColumn() > 0) {
    fwrite(STDOUT, "This local demo claims batch is already seeded; no records were added.\n");
    exit(0);
}

$employeeId = $connection->query(
    "SELECT id FROM employees
     WHERE employment_status = 'Active' AND employment_type = 'Full-time'
     ORDER BY id
     LIMIT 1"
)->fetchColumn();
if ($employeeId === false) {
    throw new RuntimeException('An active full-time employee is required before seeding local demo claims.');
}

$today = new DateTimeImmutable('today');
$claims = $additionalBatch
    ? [
        [
            'expense_type' => 'Official Business',
            'claim_amount' => '2400.00',
            'expense_date' => $today->modify('-4 days')->format('Y-m-d'),
            'status' => 'Approved',
            'review_notes' => $seedMarker . ': approved reimbursement sample for payroll testing only; not a real claim.',
        ],
        [
            'expense_type' => 'Transportation',
            'claim_amount' => '275.00',
            'expense_date' => $today->modify('-5 days')->format('Y-m-d'),
            'status' => 'Pending Approval',
            'review_notes' => $seedMarker . ': pending sample for claims workflow testing only; not a real claim.',
        ],
        [
            'expense_type' => 'Medical',
            'claim_amount' => '990.00',
            'expense_date' => $today->modify('-6 days')->format('Y-m-d'),
            'status' => 'Returned for Revision',
            'review_notes' => $seedMarker . ': returned sample for claims workflow testing only; not a real claim.',
        ],
    ]
    : [
        [
            'expense_type' => 'Official Business',
            'claim_amount' => '1250.00',
            'expense_date' => $today->format('Y-m-d'),
            'status' => 'Approved',
            'review_notes' => $seedMarker . ': approved reimbursement sample for payroll testing only; not a real claim.',
        ],
        [
            'expense_type' => 'Transportation',
            'claim_amount' => '420.00',
            'expense_date' => $today->modify('-1 day')->format('Y-m-d'),
            'status' => 'Pending Approval',
            'review_notes' => $seedMarker . ': pending sample for claims workflow testing only; not a real claim.',
        ],
        [
            'expense_type' => 'Medical',
            'claim_amount' => '780.00',
            'expense_date' => $today->modify('-2 days')->format('Y-m-d'),
            'status' => 'Returned for Revision',
            'review_notes' => $seedMarker . ': returned sample for claims workflow testing only; not a real claim.',
        ],
        [
            'expense_type' => 'Miscellaneous',
            'claim_amount' => '350.00',
            'expense_date' => $today->modify('-3 days')->format('Y-m-d'),
            'status' => 'Rejected',
            'review_notes' => $seedMarker . ': rejected sample for claims workflow testing only; not a real claim.',
        ],
    ];

$connection->beginTransaction();
try {
    $insert = $connection->prepare(
        'INSERT INTO claims
            (employee_id, expense_type, claim_amount, expense_date, receipt_attachment, status, review_notes)
         VALUES
            (:employee_id, :expense_type, :claim_amount, :expense_date, \'\', :status, :review_notes)'
    );
    foreach ($claims as $claim) {
        $insert->execute(['employee_id' => $employeeId] + $claim);
    }
    $connection->commit();
} catch (Throwable $exception) {
    if ($connection->inTransaction()) {
        $connection->rollBack();
    }
    throw $exception;
}

$seedCount = count($claims);
$batchLabel = $additionalBatch ? 'additional' : 'initial';
fwrite(STDOUT, "Seeded {$seedCount} {$batchLabel} synthetic local claims. No employee identifiers were displayed.\n");
