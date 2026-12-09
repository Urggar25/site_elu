<?php
declare(strict_types=1);

require_once __DIR__ . '/contact_sql_workbench_guard.php';
contact_workbench_boot();
contact_workbench_require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
if (!isset($_SESSION['contact_workbench_csrf'])) {
    $_SESSION['contact_workbench_csrf'] = bin2hex(random_bytes(32));
}
$token = htmlspecialchars($_SESSION['contact_workbench_csrf'], ENT_QUOTES, 'UTF-8');
session_write_close();
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Content-Security-Policy: default-src \'none\'; script-src \'self\'; style-src \'self\'; connect-src \'self\'; base-uri \'none\'; form-action \'none\'; frame-ancestors \'none\'');
header('Referrer-Policy: no-referrer');
?>
<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="contact-workbench-token" content="<?= $token ?>">
<title>Atelier SQL • Site Député</title>
<link rel="stylesheet" href="../assets/contact-sql-workbench.css?v=3">
<script src="../assets/contact-sql-workbench.js?v=3" defer></script>
</head>
<body>
<main>
<header>
<p class="label">Copie de test • Aucun effet sur le site en ligne</p>
<h1>Rechercher et modifier un contact</h1>
<p>Les changements sont enregistrés dans la copie SQL de travail. Le JSON source et le miroir de référence restent intacts.</p>
</header>
<form id="filters">
<label>Commune exacte <input name="city" maxlength="255"></label>
<label>Début du nom <input name="lastNamePrefix" maxlength="255"></label>
<label>Début du prénom <input name="firstNamePrefix" maxlength="255"></label>
<?php if (defined('SITE_SQL_CONTACT_FILTERS') && SITE_SQL_CONTACT_FILTERS === true): ?>
<label>Mots-clés à inclure <input name="keywordIds" placeholder="Séparés par une virgule"></label>
<label>Mots-clés à exclure <input name="keywordExcludeIds" placeholder="Séparés par une virgule"></label>
<label>Correspondance <select name="keywordMode"><option value="OR">Au moins un</option><option value="AND">Tous</option></select></label>
<label><span>Inclure les fiches décédées</span><input name="includeDeceased" type="checkbox" value="1"></label>
<?php endif; ?>
<button type="submit">Rechercher</button>
</form>
<?php if (defined('SITE_SQL_CONTACT_LIFECYCLE') && SITE_SQL_CONTACT_LIFECYCLE === true): ?>
<section aria-labelledby="create-title">
<h2 id="create-title">Créer une fiche dans la copie</h2>
<p id="create-status" role="status" aria-live="polite"></p>
<form id="create-contact">
<label>Prénom <input name="firstName" required maxlength="255"></label>
<label>Nom <input name="lastName" required maxlength="255"></label>
<label>Commune <input name="city" maxlength="255"></label>
<button type="submit">Créer une fiche</button>
</form>
</section>
<?php endif; ?>
<p id="list-status" role="status" aria-live="polite"></p>
<div class="table-wrap">
<table>
<thead><tr><th>Nom</th><th>Prénom</th><th>Commune</th><th>Fiche</th></tr></thead>
<tbody id="contacts"></tbody>
</table>
</div>
<nav aria-label="Pagination">
<button id="previous" type="button" disabled>Page précédente</button>
<button id="next" type="button" disabled>Page suivante</button>
</nav>
<section id="editor" aria-labelledby="editor-title" hidden>
<h2 id="editor-title" tabindex="-1">Modifier la fiche</h2>
<p id="editor-status" role="status" aria-live="polite"></p>
<form id="edit-contact">
<label>Email <input name="email" type="text" inputmode="email" maxlength="320"></label>
<label>Téléphone <input name="phone" type="tel" maxlength="80"></label>
<label>Mobile <input name="mobile" type="tel" maxlength="80"></label>
<label>Notes <textarea name="notes" rows="5" maxlength="16000"></textarea></label>
<button id="save" type="submit">Enregistrer dans la copie</button>
<button id="reload" type="button">Recharger cette fiche</button>
</form>
<?php if (defined('SITE_SQL_CONTACT_LIFECYCLE') && SITE_SQL_CONTACT_LIFECYCLE === true): ?>
<form id="rename-contact" hidden>
<label>Prénom <input name="firstName" required maxlength="255"></label>
<label>Nom <input name="lastName" required maxlength="255"></label>
<label>Commune <input name="city" maxlength="255"></label>
<button type="submit">Enregistrer l’identité</button>
</form>
<button id="retire-contact" type="button">Archiver dans la copie</button>
<?php endif; ?>

</section>
</main>
</body>
</html>
