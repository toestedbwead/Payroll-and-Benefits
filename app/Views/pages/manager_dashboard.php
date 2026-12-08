<?php
require_once __DIR__ . '/../partials/view_guard.php';
preventDirectViewAccess(__FILE__);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manager Workspace · Payroll &amp; Benefits</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.tailwindcss.com"></script>
    <link rel="stylesheet" href="public/assets/design-system.css">
</head>
<body class="bg-gray-100 font-sans antialiased">
    <div class="flex h-screen flex-col overflow-hidden">
        <?php require __DIR__ . '/../partials/workspace_header.php'; ?>
        <div class="flex min-h-0 flex-1 overflow-hidden">
            <?php require __DIR__ . '/../partials/sidebar.php'; ?>
            <main class="flex min-w-0 flex-1 flex-col overflow-hidden">
                <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 overflow-y-auto p-5 sm:p-8">
                    <div>
                        <h2 class="text-2xl font-bold text-gray-900">Manager Workspace</h2>
                        <p class="mt-1 text-sm text-gray-500">Review compensation recommendations for your direct reports.</p>
                    </div>
                    <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm">
                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <div>
                                <h3 class="text-lg font-semibold text-gray-900">Team Compensation Review</h3>
                                <p class="mt-1 text-sm text-gray-500">Open an active compensation cycle to review and submit your team’s recommendations.</p>
                            </div>
                            <a href="index.php?page=compensation" class="inline-flex items-center gap-2 rounded-lg bg-slate-900 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-800">
                                Open team review <i class="bi bi-arrow-right" aria-hidden="true"></i>
                            </a>
                        </div>
                    </section>
                </div>
            </main>
        </div>
    </div>
    <?php require __DIR__ . '/../partials/workspace_scripts.php'; ?>
</body>
</html>
