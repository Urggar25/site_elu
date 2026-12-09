# Contacts SQL : validation avant la bascule

**Ne pas installer la PR de migration comme une version de production.** Le script remplit une table miroir, pas le stockage actif. Une copie réussie ne valide pas les API ni la restauration.

## Répétition sans données réelles

Depuis la racine du dépôt, sur Linux, avec la distribution MariaDB 12.3.4 décompressée et Python 3 :

    bash migration/rehearse_contacts.sh /chemin/absolu/vers/mariadb-12.3.4-linux-systemd-x86_64

Ce test utilise un répertoire temporaire privé et ne démarre aucun service réseau. Il crée 407 425 objets fictifs, avec accents, champs personnalisés, mots-clés, codes postaux avec zéro initial, une valeur JSON null pour un identifiant et un groupe de doublons. Il exécute le même SQL de copie que le brouillon, puis contrôle le nombre de lignes, le contenu de chaque fiche par ordinal, les anomalies d'identifiant et le SHA-256 du document source. Les anomalies sont conservées et signalées ; aucune fiche n'est supprimée ni fusionnée.

## Couverture applicative nécessaire

| Zone | État actuel | Critère avant activation |
| --- | --- | --- |
| Chargement et synchronisation (api/admin.php, app.js) | Le document global et sa collection sont chargés en bloc. | État administratif sans contacts ; pages et compteurs SQL ; rafraîchissement et concurrence testés. |
| Fiche, dossier de décès, édition et réparation | Les sauvegardes ciblées écrivent encore dans le JSON ; certaines réparations le relisent en entier. | Écritures par identifiant, transaction atomique quand plusieurs objets sont liés, champs inconnus intacts, lecture après écriture. |
| Import, export, recherches enregistrées, sélection globale et suppression | Plusieurs chemins manipulent toute la collection côté navigateur ou PHP. | Import et export par lots ; mêmes résultats par filtre pour la vue, les actions de masse et l'export ; aucun chargement complet sur une mutation individuelle. |
| Courriers, agenda, tâches, permanences, institutions, campagnes | Certaines fiches sont référencées par ID ; la composition des destinataires lit le JSON historique. | Résolution des références par ID ou lot ; suppression/renommage vérifiés ; filtres de mots-clés et droits équivalents ; aucun envoi sur la copie. |
| Intégrité et reprise | Le miroir est séparé du JSON. | Mesures sur une sauvegarde restaurée ; doublons/IDs absents et références orphelines chiffrés et traités explicitement ; contrôle du retour arrière après des écritures réelles. |

## Séquence sûre

1. Garder la sauvegarde complète, les fichiers annexes privés et la version de PHP et du code actifs dans un espace non public. Vérifier une restauration dans une base de test séparée. Ne jamais déposer une sauvegarde de contacts sur GitHub.
2. Sur cette base seulement, comparer l'inventaire des collections, le nombre des contacts, les annexes, les champs et les références. Tester la copie intégrale et son coût ; comparer quantité et contenu, pas seulement la présence de la table.
3. Développer et tester les lectures et écritures applicatives sur SQL, désactivées par défaut. Interdire toute bascule où un chemin continuerait à écrire une copie différente. Les fonctions de filtre, de sélection et d'envoi doivent garder le même sens. Chiffrer temps de requête, volume, mémoire et taille sur disque avant de décider du créneau.
4. Avant la production, obtenir un feu vert sur la procédure, la fenêtre et le retour arrière. Rejouer la migration à partir d'une source cohérente, avec suspension explicite des écritures ou une capture validée des changements. Ne pas supprimer le JSON d'origine.
5. Pour pouvoir revenir en arrière **après** la réouverture des écritures, valider une stratégie de report de toutes les nouvelles écritures (ou maintenir les écritures suspendues jusqu'à validation). Revenir à un JSON ancien sans ce report perdrait les changements post-bascule.

## Aperçu SQL en lecture seule (non branché au site)

Le contrat d'aperçu sépare les métadonnées administratives des contacts. Il est
désactivé par défaut et n'est pas appelé par l'interface actuelle. Sur une copie
isolée dont le nom de base se termine par `_migration`, l'administrateur peut
l'autoriser explicitement avec `SITE_SQL_CONTACT_PREVIEW = true` dans le fichier
privé de configuration. Ne pas activer ce mode sur le site en ligne.

Après restauration et installation du miroir, l'endpoint
`POST api/contact_sql_preview.php` exige la session d'un modérateur ou d'un rôle
supérieur, et un corps JSON. Toutes les actions sont des lectures, sans cache :

- `{"action":"metadata"}` : état administratif sans `localContacts`.
- `{"action":"page","limit":50,"after":"0","city":"Lure"}` : pagination
  par ordinal, au plus 200 fiches ; filtres facultatifs `city`,
  `firstNamePrefix` et `lastNamePrefix`. Réutiliser `nextCursor` avec les
  mêmes filtres ; sa valeur `null` signifie la fin.
- `{"action":"by-id","id":"ID_123"}` : recherche exacte, 409 si plusieurs
  fiches partagent l'identifiant historique. Aucune sélection arbitraire.
- `{"action":"by-ordinal","ordinal":"2"}` : fiche exacte dans **cette**
  photographie. Un ordinal n'est pas un identifiant métier durable.

Ce sous-ensemble ne remplace pas encore le filtrage actuel, la sélection globale,
l'import, les envois ni les écritures. En particulier, le JavaScript historique
reconstruit des identifiants déterministes à partir des champs de la fiche en
parcourant les contacts dans l'ordre et réécrit certaines références lors du
chargement. Avant de brancher l'interface, répertorier ces correspondances sans
écraser les identifiants source, traiter les références ambiguës et tester les
liens décès/agenda/tâches/campagnes. Tester aussi les rôles via HTTP sur
l'environnement restauré ; le test local vérifie le contrat et le SQL, pas un
navigateur authentifié.

Test reproductible sans réseau ni données réelles :

    bash migration/rehearse_read_model.sh /chemin/absolu/vers/mariadb-12.3.4-linux-systemd-x86_64

## Audit des identifiants avant de rediriger les liens

Sur la copie restaurée et figée, exporter en local des lignes brutes, sans
en-tête, séparées par une tabulation, dans l'ordre de la photographie :
`SELECT ordinal, HEX(payload) FROM migration_contacts_v1 ORDER BY ordinal`.
Exporter séparément le JSON administratif **sans** contacts avec
`SELECT JSON_REMOVE(state_json, '$.localContacts') FROM admin_state WHERE id=1`.
Conserver ces fichiers dans un emplacement privé du serveur ou du poste
autorisés, sans transfert vers GitHub ni vers un service tiers. Exécuter :

    node migration/contact_identity_audit.cjs contacts.tsv metadata.json

Seuls les nombres sont affichés. L'audit applique les fonctions historiques du
client pour calculer les identifiants, mais ne réécrit aucune fiche ni
référence. Il recense les changements d'identifiant et les liens résolus,
ambigus ou manquants, notamment décès et destinataires, agenda et présences,
campagnes, tâches, listes enregistrées et institutions. Une ambiguïté doit être
résolue sans supprimer de fiche ; ne jamais choisir arbitrairement le dernier
identifiant historique. Rejouer l'audit après modification des fonctions de
normalisation ou si une nouvelle photographie est utilisée.

## Écriture transactionnelle sur copie de répétition

`contacts_write_rehearsal.sql` crée une copie de travail séparée du miroir et
du JSON source. Le modèle PHP refuse toute base dont le nom ne finit pas par
`_migration`. Il accepte uniquement le téléphone, le mobile, l'email et les
notes pour une fiche désignée par ordinal. La version attendue empêche une
écriture tardive d'écraser une modification plus récente. Le verrou, la
modification ciblée, la vérification des valeurs et le journal sont dans la même
transaction. Le journal contient la fiche précédente : mêmes restrictions
d'accès et de sauvegarde que pour les contacts. Il ne rend pas à lui seul un
retour arrière global sûr après bascule.

L'écriture n'est reliée à aucun endpoint. Les changements d'identité, les
créations, suppressions, dossiers liés, import et export restent à adapter. Le
test `rehearse_read_model.sh` exerce le SQL sur MariaDB 12.3.4 (révision
périmée, conservation du miroir et annulation de transaction) et couvre le
comportement PHP sur une connexion simulée. Tester encore les sessions,
connexions concurrentes PDO et workflows complets en environnement restauré.

## Atelier de test des contacts

Cette interface ne remplace pas l'écran Contacts du site. Elle est invisible
sur le site actif et écrit uniquement dans la copie de travail SQL. Après la
restauration et la vérification du miroir, appliquer
`contacts_write_rehearsal.sql` **dans la base isolée seulement**. Dans le
fichier privé de cette copie (base suffixée `_migration`), ajouter :

    define('SITE_SQL_CONTACT_WORKBENCH', true);

Se connecter au site de test avec un compte administrateur et ouvrir
`/api/contact_sql_workbench.php`. L'atelier relit la copie de travail lors de
l'ouverture d'une fiche. Les recherches simples, la pagination par curseur,
l'édition de l'email, du téléphone, du mobile et des notes sont disponibles.
Les champs d'identité ne sont pas modifiables ici.

Vérifications de recette à réaliser sur la copie :

1. Rechercher une commune et des préfixes, passer à la page suivante puis revenir,
   comparer les fiches et les champs personnalisés au miroir.
2. Ouvrir la même fiche dans deux onglets. Enregistrer depuis le premier.
   Le second doit refuser son écriture périmée sans perdre son brouillon ni
   relancer automatiquement la requête.
3. Recharger la fiche et vérifier le champ, la révision, le journal et
   l'absence de changement dans la photographie d'origine.
4. Vérifier 401 sans session, 403 pour un modérateur ou un jeton invalide, et
   404 quand la configuration de l'atelier est absente ou la base non isolée.
5. Le site habituel doit continuer à fonctionner comme avant. L'atelier ne
   valide pas l'import, l'export, les filtres avancés, les courriers ni la bascule.

Le test JS fonctionne avec des réponses simulées ; le test MariaDB exécute
les requêtes sur des données fictives. Ils ne remplacent pas une recette HTTP
authentifiée ni le test de deux connexions sur l'hébergeur.

Une recette HTTP automatisée, exclusivement sur des données fictives, est
également disponible. Elle requiert PHP avec PDO MySQL, MariaDB et Python 3.
Les deux services temporaires se limitent à l'adresse de bouclage ; aucune
configuration du dépôt ni session réelle n'est utilisée.

    bash migration/rehearse_workbench_http.sh /chemin/absolu/vers/mariadb-12.3.4-linux-systemd-x86_64

Elle vérifie l'activation par défaut désactivée, les sessions et droits, le
jeton du formulaire, la pagination, la sauvegarde, le refus d'une révision
périmée et la relecture. Elle vérifie aussi que le miroir et le JSON source
restent inchangés. Deux processus PHP concurrents sont également testés : un
seul enregistrement réussit pour la même révision. La recette sur copie
restaurée reste une condition de bascule.

## Index des mots-clés et parité des sélections

Procédure à exécuter **uniquement sur la copie isolée**, après vérification
du miroir et création de la copie de travail. Ne pas laisser un nouveau
stockage modifier noms, villes, mots-clés, état décès ou type de fiche tant
que ces écritures ne maintiennent pas l'index dans la même transaction.

1. Appliquer `migration/contact_keyword_index.sql` dans la base de test.
2. Exporter le miroir sans en-tête, tabulé et trié : `SELECT ordinal,
   HEX(payload) FROM migration_contacts_v1 ORDER BY ordinal`. L'export est
   privé, tout comme la projection ; ne pas le placer dans le dossier web.
3. Projeter les mots-clés et l'état décès avec les règles du client de ce
   dépôt. Vérifier la réussite de la commande avant d'utiliser sa sortie :

       node migration/contact_keyword_projection.cjs contacts.tsv > projection.jsonl

4. Depuis la copie de test (configuration PHP de cette copie uniquement) :

       php migration/load_contact_keyword_index.php projection.jsonl

   L'import vérifie l'empreinte de chaque ligne, le nombre de fiches et le
   caractère vide de l'index avant de le déclarer prêt. Une erreur annule la
   transaction ; un fichier partiel n'est pas activé.
5. Pour l'atelier seulement, activer explicitement
   `SITE_SQL_CONTACT_FILTERS` en plus de `SITE_SQL_CONTACT_WORKBENCH`.
   L'atelier affiche alors inclusion OU/ET, exclusions et affichage des
   contacts décédés. Les institutions restent exclues de ce mode Contacts.

Les actions de test `search-page`, `search-select`, `search-export` et
`search-count` partagent le même ensemble de critères. `search-select`
renvoie les ordinaux par page et `search-export` les objets JSON par page ;
c'est un contrat d'intégration, **pas** encore la migration des exports
Excel ou des envois. Les dates, champs personnalisés, listes sauvegardées,
activité liée et mode de tri de l'écran d'origine ne sont pas basculés.

Pour préparer l'adaptation des suppressions, l'audit accepte un troisième
fichier facultatif : une liste JSON privée d'ordinaux de cette photographie
(exemple fictif `[1,2]`). Il compte les cibles absentes et celles dont
l'identité est absente, ambiguë ou liée à un dossier, agenda, courrier ou
autre module. Le compteur « noKnownObstacle » n'autorise aucune suppression :
il ne vaut que pour les collections et l'instant de l'audit. Il faudra
revalider et traiter les références dans la transaction applicative, pas
pendant la projection. Cet outil ne supprime ni n'écrit de données.

## Création et archivage de fiches en préproduction

Recréer une copie de travail et son index sur un environnement jetable avec
les scripts de cette version (ils ne migrent pas un ancien atelier sur place).
Activer `SITE_SQL_CONTACT_LIFECYCLE` **dans la configuration privée de cette
copie seulement**. L'atelier peut alors créer, renommer les fiches créées sur
cette copie et archiver une fiche non référencée. Les clients de répétition
peuvent utiliser le point d'entrée explicite `api/admin.php?action=sql-contact-rehearsal`
avec le même rôle et jeton que l'atelier. Aucune action historique n'est redirigée.

- Chaque demande a un reçu aléatoire : la répéter à l'identique ne duplique pas
  l'opération. Réutiliser le reçu avec un contenu différent est refusé.
- Une création SQL reçoit un identifiant stable de test. La modification du
  nom d'une fiche historique reste bloquée jusqu'à réconciliation des alias
  et des liens. Sur une fiche native de la copie, renommer conserve l'ID.
- Avant d'archiver, la transaction verrouille les métadonnées et vérifie les
  alias bruts ou recalculés. Elle refuse toute identité ambiguë, absente ou
  référencée, même si le lien utilise un ancien alias. L'archive est un état
  de la fiche en copie, pas une suppression du contenu. Elle disparaît des
  lectures et sélections de la copie ; le miroir source ne bouge pas.
- Rejouer `rehearse_workbench_http.sh` pour tester le reçu, la révision, le
  refus de retrait d'une fiche liée ou ambiguë et la non-modification du JSON.

Cette étape ne remplace ni les imports, ni les dossiers métier, ni le site
administratif normal. Les identifiants de test ne doivent pas être recopiés en
production.

### Rejouer une sauvegarde de dossier décès sur copie
`POST api/admin.php?action=sql-death-entity-rehearsal` (drapeau privé
`SITE_SQL_DEATH_ENTITY_REHEARSAL === true`, base `*_migration`, administrateur
et jeton de session du banc d'essai) accepte le format `entityUpdates` de
l'écran existant, dossier en premier et fiche du défunt ensuite si sa date
change ou si le dossier est créé. L'écran public ne sélectionne pas encore
cette route. Relancer `rehearse_workbench_http.sh` pour couvrir ce chemin.

Le serveur conserve les champs de la fiche SQL que ne possède pas le dossier,
résout les références par alias sans choisir au hasard, et vérifie la version
du dossier avant toute édition. Dossier, fiche, index « décès » et journal sont
validés ensemble. En cas d'échec rien ne doit être enregistré. Le chemin ne
charge pas la liste des contacts dans PHP et ne la modifie pas dans le JSON.
Il met encore à jour dans MariaDB les métadonnées contenues dans le gros JSON :
séparer ces métadonnées reste indispensable avant la bascule. Ne pas utiliser
ce chemin avec des écrans ouverts sur l'ancien stockage ; pas de double
écriture ni de réconciliation automatique. Aucun courrier n'est envoyé.

### Séparer l’état administratif des fiches dans la copie
Sur une base de répétition suffixée `_migration`, déjà pourvue du miroir exact
et de la copie de travail, créer `migration_admin_metadata_v1` avec
`migration/admin_metadata_rehearsal.sql`, puis exécuter
`php migration/load_admin_metadata.php`. L’initialisation échoue si une
fiche manque, diffère du JSON, ou si les métadonnées existent déjà. Elle garde
l’empreinte de l’état historique et pointe vers une seule photographie.

Avec `SITE_SQL_ADMIN_COMPACT === true`, la route administrative de répétition
`api/admin.php?action=sql-metadata-rehearsal` lit cet état sans la liste des
contacts. Son POST accepte seulement le réglage de navigation mobile, avec
jeton de session et version récente. Les sauvegardes de dossiers décès de
répétition et le contrôle de références avant archivage utilisent les mêmes
métadonnées. Le JSON d’origine n’est plus réécrit dans ces parcours de
répétition. Aucun écran de production n’utilise encore ces routes. Le mode
normal garde son comportement tant que l’intégration n’est pas achevée.


## Rattrapage de la photographie déjà copiée (PR #40)

**Ce parcours est une préparation sur copie isolée, pas la bascule Hostinger.**
La table `migration_contacts_v1` est une photographie historique vérifiée au
moment de sa création. Ne pas relancer `contacts_set_based.sql` dessus.
Si le JSON a changé depuis, l'ancienne initialisation des métadonnées refuse
à juste titre de continuer.

Pour répéter le rattrapage sur une base suffixée `_migration`, partir du
miroir historique et du JSON actuel cohérent. Fermer les accès d'écriture
à cette copie (y compris les tâches automatiques, autres API et anciens
onglets) et les laisser fermés pendant toute la préparation. Ne pas
réutiliser une copie de travail où l'atelier a déjà enregistré des fiches.

1. Si elles n'existent pas encore, créer les tables avec
   `contacts_write_rehearsal.sql` (copie SQL du miroir, pas une nouvelle
   extraction du JSON), `contact_keyword_index.sql`,
   `admin_metadata_rehearsal.sql` et `contact_snapshot_catchup.sql`.
   Ne pas appliquer ces DDL à un atelier déjà indexé.
2. Exécuter `php migration/reconcile_contact_snapshot.php --frozen-rehearsal`.
   L'outil verrouille l'état source et l'index, exige une copie de travail
   encore identique au miroir, applique les différences par position
   (créations, modifications, déplacements et suppressions), puis contrôle
   le nombre et le contenu de chaque ligne par ordinal. Il ne modifie ni
   le miroir ni le JSON. Les doublons et les IDs absents sont conservés.
   Les seuls résultats CLI sont des compteurs.
3. Exporter **la copie de travail** (pas le miroir ancien) en privé :
   `SELECT ordinal, HEX(payload) FROM migration_contacts_work_v1 ORDER BY ordinal`.
   Exécuter `node migration/contact_identity_audit.cjs contacts.tsv metadata.json`
   avec les métadonnées du même état figé, puis
   `node migration/contact_keyword_projection.cjs contacts.tsv > projection.jsonl`.
   Contrôler le succès du processus avant l'étape suivante.
4. Exécuter `php migration/load_contact_keyword_index.php projection.jsonl --reconciled`
   puis `php migration/load_admin_metadata.php --reconciled`. Les chargeurs
   refusent une empreinte de JSON différente de celle enregistrée au rattrapage.
   Les empreintes des fiches projetées sont contrôlées individuellement.
5. Pour la recette synthétique :
   `bash migration/rehearse_contact_catchup.sh /chemin/absolu/vers/mariadb-12.3.4-linux-systemd-x86_64`.
   Ce test nécessite PHP/PDO MySQL, Node et MariaDB et ne lit aucune
   configuration du site. Il couvre un changement de fiche, une insertion,
   un déplacement, une suppression, un doublon, un ID absent, la dérive du
   JSON et la conservation des deux sources historiques.

Le rattrapage ne déduit pas d'identité métier à partir d'une position :
si une insertion décale un long suffixe, de nombreuses positions devront
être réécrites. C'est un coût de préparation ponctuel, non celui d'une
écriture applicative. Le balayage JSON_TABLE et la vérification exhaustive
doivent être mesurés sur une base représentative ; ils peuvent dépasser
la limite SQL de l'hébergeur. La transaction annule les changements en cas
d'échec. Ne pas utiliser un ordinal historique comme lien métier.

### Bascule de production : menu « Migration SQL »

Les garde-fous `_migration` restent pour les copies de répétition. La base du
site suit uniquement la phase enregistrée dans `migration_activation_v1`
(`api/contact_sql_activation.php`) : `legacy` (JSON historique), `locked`
(écritures historiques refusées, préparation), `verifying` (SQL actif, réservé
aux administrateurs), `active` (SQL pour tous). Aucun drapeau de configuration
n'est nécessaire et aucun autre chemin ne change la phase.

Administration > Options > Migration SQL, compte administrateur, sur un
créneau calme, page laissée ouverte pendant les étapes longues :

1. Préconditions : MariaDB, intl, miroir existant, JSON lisible, taille des paquets.
2. Préparation : tables SQL et copie de travail **depuis le miroir** (par lots de
   10 000, reprise possible). La copie initiale depuis le JSON n'est pas refaite.
3. Verrou : toutes les écritures de `api/admin.php` vers le JSON sont refusées (423).
4. Rattrapage : la copie de travail est alignée sur le JSON actuel et vérifiée fiche par fiche.
5. Index : projection mots-clés/identifiants calculée dans le navigateur avec les
   fonctions de `app.js`, chaque lot contrôlé par SHA-256 côté serveur, puis index d'identité.
6. Métadonnées : état administratif sans contacts, issu du même JSON.
7. Intégrité : comptages, couverture des index, JSON inchangé depuis le rattrapage.
   Doublons, identifiants absents et liens orphelins sont chiffrés et acceptés
   explicitement ; rien n'est supprimé ni fusionné.
8. Activation : refusée si le JSON a changé depuis le rattrapage.
9. Contrôles fonctionnels sur les routes SQL réelles (pages, fiches, recherche, listes).
10. Réouverture : phase `active`.

« Revenir au JSON historique » est proposé jusqu'à l'étape 10 ; les écritures SQL
faites pendant la vérification sont alors abandonnées. Après l'étape 10, le JSON
historique est conservé mais n'est plus mis à jour. Test : `php migration/test_contact_migration.php`.

## Opérations de masse en mode SQL

`api/contact_sql_bulk.php`, appelé par `admin.php?action=sql-screen` (actions
`bulk-*` et `repair-*`), couvre la suppression d'une sélection, la liste manuelle
créée depuis une sélection, les mots-clés en masse et la réparation de
l'encodage. Le périmètre (sélection, résultats, liste, base) est recalculé par le
serveur avec `contact_screen_plan` ; un nombre différent de celui affiché est
refusé. Chaque opération prend le verrou d'index puis les métadonnées, journalise
les fiches avant modification, relit ce qui a été écrit et utilise un reçu
unique. La suppression retire les liens agenda, campagnes, listes, tâches,
permanences, institutions et dossiers décès ; elle est refusée si un lien est
partagé avec un doublon hors sélection ou s'il reste une référence ailleurs.
Limites : 300 000 fiches supprimées, 50 000 fiches pour les mots-clés, 20 000
membres pour une liste, 500 corrections d'encodage par requête.

### Mise à jour de fiches depuis un fichier (Excel/CSV)

`api/contact_sql_excel.php` (actions `bulk-identity`, `bulk-match`, `bulk-update`)
remplace l'index construit dans le navigateur. La clé d'identité est celle de
`bulk-contact-update.js` (nom, nom d'usage ou de naissance + premier prénom +
commune ou date de naissance) ; la CI compare les clés PHP à celles du JavaScript.
Les tables dérivées `migration_contact_identity_v2` et
`migration_contact_identity_state_v2` sont créées au premier usage et
reconstructibles : chaque entrée garde la révision dont elle provient, toute
entrée absente ou périmée est recalculée sous le verrou d'index avant une
recherche ou une écriture. La première prévisualisation construit l'index par pas
de 5 000 fiches (environ 80 appels pour 407 425 fiches), les suivantes ne
recalculent que les fiches modifiées. Extension PHP `intl` requise.

Seules les identités du fichier sont recherchées, par lots de 1 000, et seuls les
champs utiles à la prévisualisation sont renvoyés. L'enregistrement se fait par
lots de 200 fiches, chacun atomique, avec reçu, journal et relecture : une fiche
modifiée depuis la prévisualisation ou un homonyme créé entre-temps annule le lot
et arrête l'import, sans fusion ni création au hasard. Les lots déjà enregistrés
restent valides ; une nouvelle prévisualisation les montre inchangés.
L'identifiant historique d'une fiche n'est jamais réécrit (les fiches créées
reçoivent un identifiant `SQL_…`).

Test sur données fictives (service MariaDB jetable, la base `bulktest_migration`
est supprimée puis recréée) : `CONTACT_BULK_TEST_DB_HOST=127.0.0.1
CONTACT_BULK_TEST_DB_PASSWORD=… php migration/test_contact_bulk.php`. Sans ces
variables, seules les règles PHP sont testées. La CI exécute les deux.

## Campagnes mail en mode SQL

`api/mail_campaigns.php` n'est plus bloqué en mode SQL : les destinataires sont
calculés par `api/contact_sql_mail.php` à partir de la liste compilée par
`contact_screen_plan`. Listes dynamiques, manuelles, hybrides, fusionnées et
figées gardent donc leurs critères exacts, sans élargissement. Restent appliqués :
consentement explicite, adresse valide, désinscriptions, dédoublonnage par
adresse (ordre historique des fiches), limite de 250 destinataires par campagne
et de 1 000 par jour et par compte, modèles et variables `{{prenom}}`, `{{nom}}`,
`{{commune}}`, historique. Les personnes décédées sont exclues.
Sur une base `*_migration`, tout envoi est simulé (statut `simulated`, aucun appel
au prestataire), y compris sans clé Brevo.

## Institutions en mode SQL

`api/contact_sql_institutions.php` (actions `inst-*`) raccorde l'annuaire des
mairies, le changement de maire, la création et la modification d'une mairie, la
réorganisation des fiches institutionnelles et l'import des maires et adjoints.
L'index dérivé (tables `migration_contact_identity_v2`) porte aussi les clés de
commune, d'homonymie dans la commune, de nom d'élu et de lien vers une
institution : l'annuaire ne lit que la commune et les fiches liées, l'import ne
lit que les maires actuels et les personnes nommées dans le fichier, la
réorganisation parcourt la base par lots de 2 000 côté serveur.
Chaque action est une transaction : fiches à leur révision, créations (même
règle d'identifiant que le navigateur, suffixe `_2`, `_3`…), mairies remplacées
seulement si leur `updatedAt` n'a pas changé. Une référence de contact doit être
un identifiant historique unique ; une référence absente ou ambiguë annule
l'action. Une fiche ne devient institution que par la réorganisation
(administrateur) et sort alors des personnes (`institution=1`). Pas de
sauvegarde JSON complète en mode SQL : chaque fiche est journalisée avant
écriture.

## Dossiers décès et courriers en mode SQL

`api/contact_sql_letters.php` (action `letter-mark`) enregistre « courrier
généré » et « réponse reçue » pour un proche d'un dossier décès ou un courrier
spécial : le statut est recalculé côté serveur à partir de la version affichée
(`updatedAt`), et la note (ou le commentaire de réponse) est ajoutée à la fiche
du destinataire dans la même transaction, journalisée. Un destinataire dont
l'identifiant historique est en double est refusé ; un destinataire retiré ne
reçoit pas de note. Les courriers spéciaux, modèles Word et relations passent
par `metadata-changes` ; les dossiers décès n'y sont acceptés que pour le
renommage d'une relation ou la réaffectation d'un modèle supprimé, tout le
reste passe par `death-entity`.

## Exports Excel et listes figées en mode SQL

Les exports d'une liste enregistrée (par adresse, par mot-clé en plusieurs
onglets, par personne avec civilité M./Mme) lisent les membres par pages de
5 000 via `bulk-rows`, avec seulement les champs utiles, et s'arrêtent si une
définition de liste change pendant la lecture. La limite passe de 10 000 à
300 000 fiches. Les répétitions entre listes fusionnées sont comptées côté
serveur (`countOnly`). « Figer » crée côté serveur une liste `isSnapshot` à
partir des membres actuels (50 000 au plus, identifiants uniques seulement,
confirmation si des doublons historiques sont écartés). L'ajout à une liste
depuis la fiche contact enregistre l'identifiant unique de la fiche.
L'ancienne action `list-export-rows` est supprimée.

## Autres écrans en mode SQL

Tableau de bord, trombinoscope (recherche de fiche côté serveur), modèles,
mots-clés, champs contact, carte de campagne, page d'accueil, actualités,
photothèque, support, réseaux, carte GeoJSON et plugins sont ouverts en mode SQL.
Leurs collections passent par `metadata-changes` (objets acceptés pour
`campaign` et `photoLibrary`, liens du trombinoscope validés). La carte de
campagne reçoit les contacts comptés par texte exact de commune et attribution
(`terrain-groups`) ; « Attribuer », « Sans commune » et « Automatique »
réécrivent toutes les fiches de la commune en une transaction journalisée,
vérifiée contre l'effectif affiché (`terrain-assign`). Les contacts sans commune
se corrigent depuis leur fiche. Supprimer un champ contact le retire des
formulaires sans effacer les valeurs déjà saisies dans les fiches. La recherche
interne renvoie vers l'écran contacts avec le texte cherché.
