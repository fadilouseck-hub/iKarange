<?php

/**
 * Online subscription with underwriting approval — core services (docs/subscription/DESIGN.md).
 * One require for the mobile API, the back-office, the installer and the CLI scripts:
 *
 *   require_once basePath('src/core/Subscription/autoload.php');
 *   $apps = new SubscriptionApplications(db(), orgId());          // lang 'fr' (back-office) or 'en'
 *
 * Classes: SubscriptionException, SubSupport (Support.php), SubscriptionSettings, SubscriptionCatalog,
 * SubscriptionMatrix, SubscriptionQuestionnaire, UnderwritingEngine (Engine.php), SubscriptionNotifier,
 * SubscriptionDocuments, SubscriptionApplications, SubscriptionAdjustment, SubscriptionAiReview, SubscriptionSetup,
 * SubscriptionCoverage (Coverage.php: online cover and waiting periods of a member),
 * plus the generic Mailer, Pdf and SecureFiles (src/core/).
 */

$coreDir = dirname(__DIR__);
require_once $coreDir . '/SecureFiles.php';
require_once $coreDir . '/Pdf.php';
require_once $coreDir . '/Mailer.php';
require_once __DIR__ . '/Support.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/Matrix.php';
require_once __DIR__ . '/Questionnaire.php';
require_once __DIR__ . '/Engine.php';
require_once __DIR__ . '/Notifier.php';
require_once __DIR__ . '/Documents.php';
require_once __DIR__ . '/AiReview.php';
require_once __DIR__ . '/Adjustment.php';
require_once __DIR__ . '/Setup.php';
require_once __DIR__ . '/Coverage.php';
require_once __DIR__ . '/Applications.php';
unset($coreDir);
