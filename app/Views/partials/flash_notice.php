<?php
$noticeData = is_array($notice ?? null) ? $notice : null;
if ($noticeData !== null):
    $noticeType = ($noticeData['type'] ?? '') === 'success' ? 'success' : 'error';
    $noticeMessage = (string) ($noticeData['message'] ?? '');
    if ($noticeType === 'success'):
?>
        <div class="pointer-events-none fixed inset-x-0 top-20 z-[100] flex justify-center px-4 sm:justify-end sm:px-6" aria-live="polite">
            <div data-auto-dismiss-toast role="status" class="pointer-events-auto flex w-full max-w-md items-start gap-3 rounded-xl border border-emerald-200 bg-white px-4 py-3 text-sm text-emerald-900 shadow-lg transition duration-200">
                <i class="bi bi-check-circle-fill mt-0.5 text-emerald-600" aria-hidden="true"></i>
                <p class="min-w-0 flex-1"><?= htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8') ?></p>
                <button type="button" data-dismiss-toast aria-label="Dismiss notification" class="shrink-0 rounded p-1 text-emerald-700 hover:bg-emerald-50">
                    <i class="bi bi-x-lg" aria-hidden="true"></i>
                </button>
            </div>
        </div>
<?php
    else:
?>
        <div role="alert" class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
            <?= htmlspecialchars($noticeMessage, ENT_QUOTES, 'UTF-8') ?>
        </div>
<?php
    endif;
endif;
?>
