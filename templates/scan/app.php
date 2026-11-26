<?php
/**
 * De deurscanner. Een zelfstandige pagina zonder thema, zonder afhankelijkheden.
 *
 * Ontworpen voor de praktijk: een telefoon van de bardienst, half duister, een
 * rij gasten, en wifi die er soms wel en soms niet is. Alles wat nodig is om
 * te beslissen staat op het toestel; de server is alleen nodig om bij te
 * werken.
 *
 * @var string $api_base
 * @var string $manifest_url
 * @var string $sw_url
 * @var string $jsqr_url
 * @var string $icon_url
 * @var string $venue_name
 * @var string $version
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}
?><!DOCTYPE html>
<html lang="<?php echo esc_attr(substr(get_locale(), 0, 2)); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#111111">
<meta name="robots" content="noindex,nofollow">
<link rel="manifest" href="<?php echo esc_url($manifest_url); ?>">
<?php
/*
 * iOS kijkt niet naar het manifest. Zonder deze drie regels maakt Safari bij
 * "zet op beginscherm" een schermafdruk als pictogram, opent hij de scanner in
 * een tabblad met adresbalk, en heet hij naar de paginatitel.
 */
?>
<link rel="apple-touch-icon" href="<?php echo esc_url($icon_url); ?>">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
<meta name="apple-mobile-web-app-title" content="<?php esc_attr_e('Door scan', 'smooth-entree'); ?>">
<title><?php
/* translators: %s: venue name */
echo esc_html(sprintf(__('Door scan %s', 'smooth-entree'), $venue_name)); ?></title>
<?php wp_print_styles('smoothentree-scan'); ?>
</head>
<body>

<header>
  <span class="dot" id="net" title="verbinding"></span>
  <strong id="eventName"><?php echo esc_html__('Door scan', 'smooth-entree'); ?></strong>
  <span class="count" id="count"></span>
</header>

<main>
  <section class="panel" id="setup">
    <p><?php esc_html_e('This device is not registered yet. Scan the QR code from the admin screen, or paste the token below.', 'smooth-entree'); ?></p>
    <input id="tokenInput" placeholder="<?php esc_attr_e('Device token', 'smooth-entree'); ?>" autocomplete="off">
    <button class="primary" id="saveToken" style="margin-top:8px;"><?php esc_html_e('Register', 'smooth-entree'); ?></button>
  </section>

  <section class="panel" id="picker" hidden>
    <div class="muted"><?php esc_html_e('Choose the event', 'smooth-entree'); ?></div>
    <ul class="list" id="eventList"></ul>
  </section>

  <section id="scanner" hidden>
    <?php
    /*
     * Twee dingen die de deur moet weten, boven de camera zodat niemand ze
     * mist. Zonder verbinding zien de telefoons elkaars scans niet; en liet
     * deze telefoon toch iemand binnen wiens kaartje al gebruikt was, dan
     * staat dat hier na het synchroniseren tot iemand op OK tikt.
     */
    ?>
    <p class="offline-warn" id="offlineWarn" hidden><?php esc_html_e('No connection: this phone and the other door phones cannot see each other\'s scans.', 'smooth-entree'); ?></p>
    <?php
    /*
     * Hoofdscanner of hulpscanner, en op een hulpscanner of hij nu mag
     * scannen (docs/17-hoofdtoestel.md). Daaronder de vragen bij overnemen en
     * bij een vergeten hoofdscanner; het script vult de tekst en de knoppen.
     */
    ?>
    <p class="role-line" id="roleLine" hidden></p>
    <button id="ownRiskBtn" hidden><?php esc_html_e('Scan on my own', 'smooth-entree'); ?></button>
    <div class="panel alert" id="askPanel" hidden>
      <p id="askText" style="margin:0;"></p>
      <div class="row">
        <button class="primary" id="askYes"></button>
        <button id="askNo"></button>
      </div>
    </div>
    <div class="panel alert" id="conflictPanel" hidden>
      <strong><?php esc_html_e('Let in, but not valid after all', 'smooth-entree'); ?></strong>
      <ul class="list" id="conflictList"></ul>
      <button id="conflictSeen"><?php esc_html_e('OK', 'smooth-entree'); ?></button>
    </div>
    <video id="video" playsinline muted></video>
    <div class="panel" style="margin-top:12px;">
      <div class="row">
        <button id="manualBtn"><?php esc_html_e('Enter code', 'smooth-entree'); ?></button>
        <button id="searchBtn"><?php esc_html_e('Search by name', 'smooth-entree'); ?></button>
      </div>
      <button id="sellBtn" style="margin-top:8px;"><?php esc_html_e('Sell a ticket', 'smooth-entree'); ?></button>
      <button id="doorPayBtn" style="margin-top:8px;" hidden><?php esc_html_e('To pay at the door', 'smooth-entree'); ?></button>
      <button id="undoBtn" style="margin-top:8px;" hidden><?php esc_html_e('Undo last check-in', 'smooth-entree'); ?></button>
      <button id="syncBtn" style="margin-top:8px;"><?php esc_html_e('Update now', 'smooth-entree'); ?></button>
      <button id="becomeMainBtn" style="margin-top:8px;" hidden><?php esc_html_e('Become main scanner', 'smooth-entree'); ?></button>
      <p class="muted" id="status" style="margin:10px 0 0;"></p>
    </div>
    <div class="panel" id="sellPanel" hidden>
      <div class="muted"><?php esc_html_e('Sell at the door', 'smooth-entree'); ?></div>
      <ul class="list" id="sellTypes"></ul>
      <div class="row" style="margin-top:8px;">
        <button id="sellCash" class="primary"><?php esc_html_e('Cash', 'smooth-entree'); ?></button>
        <button id="sellCard"><?php esc_html_e('Card', 'smooth-entree'); ?></button>
      </div>
      <p class="muted" id="sellStatus" style="margin:10px 0 0;"></p>
    </div>
    <div class="panel" id="doorPayPanel" hidden>
      <div class="muted"><?php esc_html_e('Could not pay online because of a fault at the payment service. Collect the amount, then tap cash or card: the guest is checked in straight away.', 'smooth-entree'); ?></div>
      <ul class="list" id="doorPayList"></ul>
      <p class="muted" id="doorPayStatus" style="margin:10px 0 0;"></p>
    </div>
    <div class="panel" id="searchPanel" hidden>
      <input id="searchInput" placeholder="<?php esc_attr_e('Name or order number', 'smooth-entree'); ?>" autocomplete="off">
      <ul class="list" id="searchResults"></ul>
    </div>
  </section>
</main>

<div id="verdict">
  <div class="mark" id="vMark"></div>
  <div class="who" id="vWho"></div>
  <div class="seat" id="vSeat"></div>
  <div class="why" id="vWhy"></div>
  <button class="act" id="vClose"><?php esc_html_e('Next', 'smooth-entree'); ?></button>
</div>

<?php wp_print_scripts('smoothentree-scan'); ?>
</body>
</html>
