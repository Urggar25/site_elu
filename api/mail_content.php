<?php
declare(strict_types=1);

// Contenu HTML contrôlé : aucun HTML arbitraire, aucun lien de suivi ajouté.
function mail_content_setup(PDO $db): void {
    $db->exec("CREATE TABLE IF NOT EXISTS mail_campaign_images (
        id CHAR(32) PRIMARY KEY, mime VARCHAR(32) NOT NULL, content MEDIUMBLOB NOT NULL,
        created_by VARCHAR(64) NOT NULL, created_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS mail_campaign_content (
        campaign_id VARCHAR(64) PRIMARY KEY, blocks_json MEDIUMTEXT NOT NULL,
        report_tag VARCHAR(64) NOT NULL UNIQUE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
function mail_content_escape(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function mail_content_link(string $url): bool {
    return strlen($url) <= 2048 && !preg_match('/[\x00-\x20\x7f]/', $url)
        && filter_var($url, FILTER_VALIDATE_URL) !== false
        && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true)
        && parse_url($url, PHP_URL_USER) === null && parse_url($url, PHP_URL_PASS) === null;
}
function mail_content_blocks(PDO $db, array $template): array {
    $raw = $template['blocks'] ?? [];
    if (!is_array($raw) || !$raw) return [['type'=>'text','text'=>(string)($template['body'] ?? '')]];
    if (count($raw) > 24) throw new InvalidArgumentException('24 blocs maximum par modèle.');
    $out = []; $images = 0; $length = 0;
    $find = $db->prepare('SELECT 1 FROM mail_campaign_images WHERE id=?');
    foreach ($raw as $block) {
        if (!is_array($block)) throw new InvalidArgumentException('Bloc invalide.');
        if (($block['type'] ?? '') === 'text') {
            $value = trim((string)($block['text'] ?? ''));
            $length += strlen($value);
            if ($length > 80000) throw new InvalidArgumentException('Contenu trop long.');
            if ($value !== '') $out[] = ['type'=>'text','text'=>$value];
        } elseif (($block['type'] ?? '') === 'image') {
            $id = (string)($block['id'] ?? '');
            $url = trim((string)($block['link'] ?? ''));
            $alt = trim((string)($block['alt'] ?? ''));
            if (++$images > 8 || !preg_match('/^[a-f0-9]{32}$/D', $id) || ($url !== '' && !mail_content_link($url)) || strlen($alt) > 800) throw new InvalidArgumentException('Image ou lien invalide (8 images maximum).');
            $find->execute([$id]);
            if (!$find->fetchColumn()) throw new InvalidArgumentException('Une image est introuvable.');
            $out[] = ['type'=>'image','id'=>$id,'alt'=>$alt,'link'=>$url];
        } else throw new InvalidArgumentException('Type de bloc inconnu.');
    }
    if (!$out) throw new InvalidArgumentException('Le contenu est vide.');
    return $out;
}
function mail_content_image_url(string $id): string {
    return site_base_url() . '/api/mail_campaigns.php?action=image&id=' . rawurlencode($id);
}
function mail_content_html(array $blocks, array $contact, string $unsubscribe): string {
    $html = '<!doctype html><html lang="fr"><body style="margin:0;background:#f4f5f7"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:16px"><table role="presentation" width="100%" style="max-width:620px;background:white;border-radius:8px;font:16px Arial,sans-serif;color:#17233c" cellpadding="24" cellspacing="0"><tr><td>';
    foreach ($blocks as $block) {
        if ($block['type'] === 'text') {
            $html .= '<p style="line-height:1.55;margin:0 0 18px">' . nl2br(mail_content_escape(mailer_render($block['text'], $contact))) . '</p>';
        } else {
            $image = '<img src="' . mail_content_escape(mail_content_image_url($block['id'])) . '" alt="' . mail_content_escape($block['alt']) . '" width="572" style="display:block;border:0;width:100%;max-width:572px;height:auto">';
            if ($block['link'] !== '') $image = '<a href="' . mail_content_escape($block['link']) . '">' . $image . '</a>';
            $html .= '<div style="margin:0 0 18px">' . $image . '</div>';
        }
    }
    return $html . '<hr style="border:0;border-top:1px solid #ddd"><p style="font-size:12px;color:#555">Pour ne plus recevoir ces messages : <a href="' . mail_content_escape($unsubscribe) . '">se désinscrire</a>.</p></td></tr></table></td></tr></table></body></html>';
}
function mail_content_plain(array $blocks, array $contact): string {
    $lines = [];
    foreach ($blocks as $block) {
        if ($block['type'] === 'text') $lines[] = mailer_render($block['text'], $contact);
        else $lines[] = trim($block['alt'] . ($block['link'] !== '' ? "\n" . $block['link'] : ''));
    }
    return implode("\n\n", array_filter($lines, static fn($value) => $value !== ''));
}
function mail_content_upload(PDO $db, array $data, array $user): array {
    $encoded = $data['content'] ?? '';
    if (!is_string($encoded) || strlen($encoded) > 2800000) throw new InvalidArgumentException('Image trop volumineuse (2 Mo maximum).');
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || strlen($bytes) > 2097152) throw new InvalidArgumentException('Image invalide.');
    $info = @getimagesizefromstring($bytes);
    $mime = $info['mime'] ?? '';
    if (!in_array($mime, ['image/png','image/jpeg','image/gif'], true) || $info[0] > 6000 || $info[1] > 6000) throw new InvalidArgumentException('Utilisez une image PNG, JPG ou GIF de moins de 6000 × 6000 pixels.');
    $id = bin2hex(random_bytes(16));
    $stmt = $db->prepare('INSERT INTO mail_campaign_images (id,mime,content,created_by,created_at) VALUES (?,?,?,?,NOW())');
    $stmt->bindValue(1,$id); $stmt->bindValue(2,$mime); $stmt->bindValue(3,$bytes,PDO::PARAM_LOB); $stmt->bindValue(4,$user['id']); $stmt->execute();
    return ['id'=>$id];
}
function mail_content_serve(PDO $db, string $id): void {
    if (!preg_match('/^[a-f0-9]{32}$/D', $id)) { http_response_code(404); exit; }
    $stmt = $db->prepare('SELECT mime,content FROM mail_campaign_images WHERE id=?'); $stmt->execute([$id]); $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) { http_response_code(404); exit; }
    header('Content-Type: '.$row['mime']); header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=86400'); header('Content-Security-Policy: default-src \'none\'');
    echo $row['content']; exit;
}
// Rapport opérationnel agrégé par campagne, sans récupération des événements individuels.
function mail_content_report(PDO $db, string $id): array {
    $stmt = $db->prepare('SELECT report_tag FROM mail_campaign_content WHERE campaign_id=?'); $stmt->execute([$id]); $tag = $stmt->fetchColumn();
    if (!$tag) return ['available'=>false,'reason'=>'Campagne antérieure à la mise en place des rapports.'];
    if (mailer_simulation()) return ['available'=>false,'reason'=>'Mode simulation : aucun envoi réel.'];
    if (!mailer_configured() || !function_exists('curl_init')) return ['available'=>false,'reason'=>'Brevo non configuré.'];
    $ch = curl_init('https://api.brevo.com/v3/smtp/statistics/aggregatedReport?'.http_build_query(['tag'=>$tag,'days'=>90]));
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,CURLOPT_HTTPHEADER=>['api-key: '.(string)BREVO_API_KEY,'Accept: application/json']]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $report = is_string($raw) ? json_decode($raw,true) : null;
    if ($code !== 200 || !is_array($report) || !isset($report['requests'])) return ['available'=>false,'reason'=>'Rapport Brevo momentanément indisponible.'];
    $metrics = [];
    foreach (['requests','delivered','hardBounces','softBounces','blocked','invalid','spamReports','unsubscribed'] as $name) $metrics[$name] = isset($report[$name]) ? max(0,(int)$report[$name]) : null;
    // Le suivi d'ouverture n'est pas activé par ce site. Ne le présenter que si la configuration privée certifie un dispositif approprié.
    $metrics['uniqueOpens'] = defined('CAMPAIGN_AGGREGATE_OPEN_REPORTING') && CAMPAIGN_AGGREGATE_OPEN_REPORTING === true && isset($report['uniqueOpens']) ? max(0,(int)$report['uniqueOpens']) : null;
    return ['available'=>true,'metrics'=>$metrics,'windowDays'=>90];
}
