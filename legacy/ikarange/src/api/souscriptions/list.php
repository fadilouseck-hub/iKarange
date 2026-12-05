<?php

/**
 * GET /api/souscriptions?status=&search=
 * Underwriting queue (DESIGN §7). status: one application status, "refund" (refund owed), "open" (submitted + info_requested + approved)
 * or empty (every status except drafts). Sorted for the underwriters: files to review first (submitted, then
 * information requested, then awaiting payment, then closed), oldest first inside each group.
 * → {data: [row], counts: {status: n}, matrix: {loaded, version}, provisionalPricing: bool}
 */

require __DIR__ . '/_guard.php';

subTry(function () {
    $service = subService();
    $status = trim((string)($_GET['status'] ?? ''));
    $search = trim((string)($_GET['search'] ?? ''));
    $rows = $service->queue($status !== '' ? $status : null, $search !== '' ? mb_substr($search, 0, 100) : null, 1000);

    $priority = array_flip(['submitted', 'info_requested', 'approved', 'active', 'rejected', 'cancelled', 'draft']);
    usort($rows, function (array $a, array $b) use ($priority) {
        $byStatus = ($priority[$a['status']] ?? 99) <=> ($priority[$b['status']] ?? 99);
        if ($byStatus !== 0) return $byStatus;
        $dateA = $a['submittedAt'] ?? $a['createdAt'];
        $dateB = $b['submittedAt'] ?? $b['createdAt'];
        return [$dateA, $a['id']] <=> [$dateB, $b['id']];
    });

    $matrix = $service->matrix()->active();
    jsonResponse([
        'data' => $rows,
        'counts' => $service->counts(),
        'matrix' => ['loaded' => $matrix !== null, 'version' => $matrix['version'] ?? null],
        'provisionalPricing' => $service->catalog()->hasProvisional(),
    ]);
});
