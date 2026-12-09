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
