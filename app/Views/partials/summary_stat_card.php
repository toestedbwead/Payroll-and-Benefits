<?php
$statCard = is_array($statCard ?? null) ? $statCard : [];
$statCardEscape = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$statCardVariants = [
    'total' => ['#1E40AF', '#1E3A8A', '#172554'],
    'approved' => ['#166534', '#14532D', '#052E16'],
    'pending' => ['#B45309', '#92400E', '#78350F'],
    'rejected' => ['#991B1B', '#7F1D1D', '#450A0A'],
    'money' => ['#172554', '#0F172A', '#020617'],
    'inactive' => ['#334155', '#1E293B', '#0F172A'],
];
$statCardVariant = is_string($statCard['variant'] ?? null) ? $statCard['variant'] : 'total';
[$statCardBackground, $statCardFooterColor, $statCardFooterHoverColor] =
    $statCardVariants[$statCardVariant] ?? $statCardVariants['total'];
$statCardIcon = is_string($statCard['icon'] ?? null)
    && preg_match('/^bi-[a-z0-9-]+$/D', $statCard['icon'])
    ? $statCard['icon']
    : 'bi-bar-chart';
$statCardLink = is_string($statCard['link'] ?? null) ? trim($statCard['link']) : '';
$statCardDescription = is_scalar($statCard['description'] ?? null) ? (string) $statCard['description'] : '';
?>
<div class="col d-flex">
    <article class="card shadow rounded-1 h-100 flex-fill summary-stat-card <?= $statCardEscape($statCardVariant) ?>" style="--summary-stat-background: <?= $statCardBackground ?>; --summary-stat-footer-color: <?= $statCardFooterColor ?>; --summary-stat-footer-hover-color: <?= $statCardFooterHoverColor ?>;">
        <div class="card-body d-flex align-items-center gap-2 p-3">
            <div class="summary-stat-card-content">
                <div class="summary-stat-card-label-row">
                    <span class="summary-stat-card-icon-column d-flex align-items-center justify-content-center">
                        <i class="bi <?= $statCardIcon ?> summary-stat-card-icon" aria-hidden="true"></i>
                    </span>
                    <p class="summary-stat-card-label mb-0"><?= $statCardEscape($statCard['label'] ?? '') ?></p>
                </div>
                <p class="summary-stat-card-value text-nowrap mb-1 tabular-nums"><?= $statCardEscape($statCard['value'] ?? '') ?></p>
                <?php if ($statCardDescription !== ''): ?>
                    <p class="summary-stat-card-description mb-0"><?= $statCardEscape($statCardDescription) ?></p>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($statCardLink !== ''): ?>
            <div class="card-footer py-1 summary-stat-card-footer">
                <a class="small d-flex justify-content-between align-items-center" href="<?= $statCardEscape($statCardLink) ?>">View details <span aria-hidden="true">→</span></a>
            </div>
        <?php endif; ?>
    </article>
</div>
