<?php
declare(strict_types=1);

require_once __DIR__.'/contact_sql_excel.php';

/*
 * Campaign map on SQL contacts: the browser receives the contacts counted by exact commune text
 * and manual attribution, and matches them to the GeoJSON with the same rules as before.
 * Attributing a commune rewrites campaignMapCommune for every record whose commune text is one
 * of the given spellings, in one journalled transaction checked against the displayed count.
 */

const CONTACT_TERRAIN_GROUPS = 50000;
const CONTACT_TERRAIN_ASSIGN = 50000;

/** Text value of a JSON scalar, as `value || ""` gives it in the browser for strings and numbers. */
function contact_terrain_text(string $path): string
{
    return "CASE WHEN JSON_TYPE(JSON_EXTRACT(c.payload,'$path')) IN ('STRING','INTEGER','UNSIGNED INTEGER','DOUBLE','DECIMAL')
        THEN CONVERT(JSON_UNQUOTE(JSON_EXTRACT(c.payload,'$path')) USING utf8mb4) COLLATE utf8mb4_bin ELSE '' END";
}

function contact_terrain_groups(PDO $db, array $input, array $actor): array
{
    $city = contact_terrain_text('$.city');
    $commune = contact_terrain_text('$.campaignMapCommune');
    $db->beginTransaction();
    try {
        $rows = $db->query("SELECT g.city,g.commune,COUNT(*) AS n FROM (SELECT $city AS city,$commune AS commune FROM migration_contacts_work_v1 c WHERE c.retired=0) g
            GROUP BY g.city,g.commune LIMIT ".(CONTACT_TERRAIN_GROUPS + 1))->fetchAll(PDO::FETCH_ASSOC);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (count($rows) > CONTACT_TERRAIN_GROUPS) throw new ContactSqlProtected('Trop de communes distinctes pour la carte.');
    return ['groups' => array_map(static fn($r) => ['city' => (string)$r['city'], 'commune' => (string)$r['commune'], 'count' => (int)$r['n']], $rows)];
}

function contact_terrain_assign(PDO $db, array $input, array $actor): array
{
    $cities = $input['cities'] ?? null;
    $commune = $input['commune'] ?? null;
    if (!is_array($cities) || !array_is_list($cities) || !$cities || count($cities) > 1000) throw new InvalidArgumentException('Communes invalides.');
    foreach ($cities as $value) if (!is_string($value) || $value === '' || strlen($value) > 1000) throw new ContactSqlProtected('Les contacts sans commune se corrigent depuis leur fiche.');
    if (!is_string($commune) || $commune === '' || mb_strlen($commune) > 200) throw new InvalidArgumentException('Commune de carte invalide.');
    $expected = contact_sql_pos($input['expected'] ?? null, 'expected', 1, CONTACT_TERRAIN_ASSIGN);
    $receipt = contact_bulk_receipt($input);
    $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
    contact_excel_require_intl();
    contact_screen_ready($db);
    contact_excel_schema($db);
    $db->beginTransaction();
    try {
        $meta = contact_bulk_lock($db);
        if (contact_bulk_replayed($db, $receipt, 'terrain-assign', $hash)) {$db->commit(); return ['replayed' => true, 'updated' => $expected];}
        $ordinals = array_map('intval', contact_lifecycle_statement($db, 'SELECT c.ordinal FROM migration_contacts_work_v1 c
            JOIN JSON_TABLE(?, \'$[*]\' COLUMNS (v VARCHAR(1000) PATH \'$\')) j ON '.contact_terrain_text('$.city').'=CONVERT(j.v USING utf8mb4) COLLATE utf8mb4_bin
            WHERE c.retired=0 ORDER BY c.ordinal', [json_encode(array_values(array_unique($cities)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)])->fetchAll(PDO::FETCH_COLUMN));
        if (count($ordinals) !== $expected) {
            throw new ContactSqlRevisionConflict('Les contacts de cette commune ont changé : '.contact_bulk_fmt(count($ordinals)).' au lieu de '.contact_bulk_fmt($expected).'. Rechargez la carte.');
        }
        $now = gmdate('Y-m-d\TH:i:s.v\Z');
        foreach (array_chunk($ordinals, CONTACT_BULK_CHUNK) as $chunk) {
            $in = contact_bulk_ints($chunk);
            contact_bulk_journal_before($db, $chunk);
            $stmt = $commune === '__AUTO__'
                ? contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET payload=JSON_REMOVE(JSON_SET(payload,'$.updatedAt',?),'$.campaignMapCommune'),revision=revision+1
                    WHERE retired=0 AND ordinal IN ".contact_bulk_in(), [$now, $in])
                : contact_lifecycle_statement($db, "UPDATE migration_contacts_work_v1 SET payload=JSON_SET(payload,'$.campaignMapCommune',?,'$.updatedAt',?),revision=revision+1
                    WHERE retired=0 AND ordinal IN ".contact_bulk_in(), [$commune, $now, $in]);
            if ($stmt->rowCount() !== count($chunk)) throw new RuntimeException('Attribution non enregistrée.');
            $check = (int)contact_lifecycle_statement($db, "SELECT COUNT(*) FROM migration_contacts_work_v1 WHERE ordinal IN ".contact_bulk_in()
                .($commune === '__AUTO__' ? " AND JSON_CONTAINS_PATH(payload,'one','$.campaignMapCommune')=0" : " AND JSON_UNQUOTE(JSON_EXTRACT(payload,'$.campaignMapCommune'))=BINARY ?"),
                $commune === '__AUTO__' ? [$in] : [$in, $commune])->fetchColumn();
            if ($check !== count($chunk)) throw new RuntimeException('Attribution non vérifiée.');
            contact_bulk_journal_after($db, $chunk);
            contact_excel_refresh($db, count($chunk), $chunk);
        }
        $version = contact_bulk_save_metadata($db, $meta['object'], $meta['object'], $actor, 'attribution commune', 'contacts',
            contact_bulk_fmt(count($ordinals)).' contact(s) · '.mb_substr($cities[0], 0, 80).' → '.$commune);
        contact_bulk_record_receipt($db, $receipt, 'terrain-assign', $hash, $ordinals[0]);
        $db->commit();
        return ['updated' => count($ordinals), 'version' => $version, 'replayed' => false];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contact_terrain_dispatch(PDO $db, array $input, array $actor): array
{
    if (function_exists('set_time_limit')) @set_time_limit(300);
    switch ($input['action'] ?? '') {
        case 'terrain-groups': return contact_terrain_groups($db, $input, $actor);
        case 'terrain-assign': return contact_terrain_assign($db, $input, $actor);
    }
    throw new InvalidArgumentException('Opération carte inconnue.');
}
