<?php
error_reporting(E_ALL);
ini_set('display_errors', 0);
ini_set('log_errors', 1);

require_once __DIR__ . '/../api/config/version.php';
// Interface texts (t(), t_html()) for the included parts
require_once __DIR__ . '/../api/helpers/functions.php';
require_once __DIR__ . '/../api/core/ApiResponse.php';

// The same security headers as in .htaccess, in case the web server does not
// set them (no mod_headers, another server)
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; "
    . "img-src 'self' data: blob:; font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; "
    . "form-action 'self'; frame-ancestors 'self'");
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="app-build" content="<?= htmlspecialchars(ApiResponse::build(), ENT_QUOTES) ?>">
    <link rel="icon" href="favicon.php">
    <title><?= t_html('ui_app.page_title') ?></title>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/components/dialoge.css?v=<?php echo time(); ?>">
    <!-- CSS Modules -->
    <link rel="stylesheet" href="css/modules/smartshifts.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/filterbar.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/annual.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/sidebar.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/berichte.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/feiertage.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/requests.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/einrichtung.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/vorlagen.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/mitarbeiter.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/abwesenheiten.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/urlaub.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/planung-dialoge.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/einstellungen.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/modules/kommunikation.css?v=<?php echo time(); ?>">
    <link rel="stylesheet" href="css/components/utilities.css?v=<?php echo time(); ?>">
</head>
<body class="app-loading">

    <!-- "What's new?" banner (shown by JS after a new version) -->
    <div id="whats-new-banner" class="whats-new-banner" hidden>
        <div class="whats-new-content">
            <span class="whats-new-icon">✨</span>
            <span class="whats-new-text">
                <strong><?= str_replace('{version}', '<span id="whats-new-version"></span>', t_html('ui_app.whats_new_title')) ?></strong>
                <a href="#" id="whats-new-link" class="whats-new-changelog-link"><?= t_html('ui_app.whats_new_link') ?></a>
            </span>
        </div>
        <button class="whats-new-close" id="whats-new-close" data-dialog-close title="<?= t_html('ui_app.close') ?>" aria-label="<?= t_html('ui_app.close') ?>">&times;</button>
    </div>

    <?php include 'html/partials/layout/header.html'; ?>

    <main>
        <!-- TABS -->
        <?php include 'html/partials/tabs/smartshifts.html'; ?>
        <?php include 'html/partials/tabs/berichte.html'; ?>
        <?php include 'html/partials/tabs/mitarbeiter.html'; ?>
        <?php include 'html/partials/tabs/bereiche.html'; ?>
        <?php include 'html/partials/tabs/abwesenheiten.html'; ?>
        <?php include 'html/partials/tabs/urlaub-admin.html'; ?>
        <?php include 'html/partials/tabs/vorlagen.html'; ?>
        <?php include 'html/partials/tabs/regeln.html'; ?>
        <?php include 'html/partials/tabs/kommunikation.html'; ?>
        <?php include 'html/partials/tabs/email.html'; ?>

    </main>

    <footer class="footer">
        <p>
            <strong>OwnShift</strong> 
            <a href="#" id="footer-version-link" class="footer-version" title="<?= t_html('ui_app.footer_changelog_title') ?>">v<?php echo APP_VERSION; ?></a>
            <?= t_html('ui_app.footer_by') ?> <a href="https://kopffrei.it" target="_blank" rel="noopener">KOPFFREI.IT</a>
        </p>
        <p class="footer-tagline"><?= t_html('ui_app.footer_tagline') ?> <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">AGPL 3.0</a><?= t_html('ui_app.footer_license_after') ?> <a data-quelltext href="#" target="_blank" rel="noopener" hidden><?= t_html('ui_app.footer_source') ?></a></p>
    </footer>

    <!-- Changelog Modal -->
    <div id="modal-changelog" class="modal">
        <div class="modal-content modal-medium">
            <div class="modal-header">
                <h2><?= t_html('ui_app.changelog_title') ?></h2>
                <button type="button" class="modal-close" id="btn-close-changelog" aria-label="<?= t_html('ui_app.close') ?>">&times;</button>
            </div>
            <div class="modal-body" id="changelog-modal-content">
                <div class="loading"><?= t_html('ui_app.changelog_loading') ?></div>
            </div>
        </div>
    </div>
</div> <!-- /.container -->

    <!-- MODALS & COMPONENTS -->
    <?php include 'html/partials/components/modal-bereich.html'; ?>
    <?php include 'html/partials/components/modal-qualifikation.html'; ?>
    <?php include 'html/partials/components/modal-mitarbeiter.html'; ?>
    <?php include 'html/partials/components/modal-abwesenheit.html'; ?>
    <?php include 'html/partials/components/modal-quick-create-shift.html'; ?>
    <?php include 'html/partials/components/modal-mitarbeiter-auswahl.html'; ?>
    <?php include 'html/partials/components/modal-calendar-export.html'; ?>
    <?php include 'html/partials/components/modal-reset-password.html'; ?>
    <?php include 'html/partials/components/modal-verfuegbarkeiten.html'; ?>
    <?php include 'html/partials/components/modal-employee-details.html'; ?>
    <?php include 'html/partials/components/modal-template-speichern.html'; ?>
    <?php include 'html/partials/components/modal-template-laden.html'; ?>
    <?php include 'html/partials/components/modal-import-woche.html'; ?>
    <?php include 'html/partials/components/modal-weiter-generieren.html'; ?>
    <?php include 'html/partials/components/modal-template-vorschau.html'; ?>
    <?php include 'html/partials/components/modal-feiertag.html'; ?>
    <?php include 'html/partials/components/modal-auto-assignment.html'; ?>
    <?php include 'html/partials/components/modal-mein-konto.html'; ?>
    <?php include 'html/partials/components/modal-nachricht.html'; ?>
    <?php include 'html/partials/components/modal-einrichtung.html'; ?>
    <?php include 'html/partials/components/modal-wochenplan-link.html'; ?>

    <!-- Scripts -->
    <script src="js/lib/qrcode.min.js"></script>
    <script type="module" src="auth.js?v=<?php echo time(); ?>"></script>
    <script type="module" src="app.js?v=<?php echo time(); ?>"></script>
</body>
</html>