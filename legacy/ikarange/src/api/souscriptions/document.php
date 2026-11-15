<?php

/**
 * GET /api/souscriptions/{id}/documents/{doc}[?inline=1]
 * A document of an application (photo, identity document…), decrypted for staff. The storage path never leaves
 * the server. Downloaded as an attachment; ?inline=1 displays images only (photo preview), in a sandbox.
 */

require __DIR__ . '/_guard.php';

subTry(function () {
    $applicationId = subRouteId();
    $documentId = subRouteId('doc');
    // The document must belong to this application of this organization.
    $stmt = db()->prepare('SELECT id FROM sub_application_documents WHERE id = ? AND application_id = ? AND org_id = ?');
    $stmt->execute([$documentId, $applicationId, orgId()]);
    $file = $stmt->fetchColumn() ? subService()->documentFile($documentId) : null;
    if (!$file) {
        jsonResponse(['error' => 'Document introuvable'], 404);
    }

    $allowed = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    $mime = in_array($file['mimeType'], $allowed, true) ? $file['mimeType'] : 'application/octet-stream';
    $inline = !empty($_GET['inline']) && str_starts_with($mime, 'image/');
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$file['fileName']) ?: 'document';

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . strlen($file['content']));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; sandbox");
    header('Cache-Control: private, no-store');
    echo $file['content'];
    exit;
});
