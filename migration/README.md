# Refonte stockage — phase préparatoire, NON ACTIVABLE

Cette branche ne modifie aucun chemin de production. Elle construit un stockage miroir indexé, conservant les éléments JSON individuellement et les valeurs non-tableaux sans perte de champs. Les identifiants, doublons historiques et ordres sont conservés. Les champs relationnels imbriqués (destinataires, mots-clés, etc.) restent dans le payload à ce stade. Ce n'est pas encore la base relationnelle finale.

## Test sur copie isolée uniquement

1. Télécharger une sauvegarde SQL complète et les fichiers privés via l'hébergeur. Vérifier la restauration sur une base de test. Ne jamais déposer la sauvegarde dans GitHub ni dans un répertoire web.
2. Installer cette branche sur un environnement de test non public, avec une configuration api/db.php pointant EXCLUSIVEMENT sur la base de test. Vérifier que la base de test ne partage ni les identifiants ni les services d'envoi de production. Désactiver les envois.
3. Arrêter toutes les écritures et tâches planifiées sur cette copie.
4. Via SSH, depuis le répertoire du projet, exécuter :

       MIGRATION_MAINTENANCE_CONFIRMED=yes php migration/run.php copy
       php migration/run.php verify

   Les opérations ne modifient pas admin_state. Les tables admin_shadow_* sont recréées logiquement à chaque copie dans une transaction. Ne pas les utiliser comme source active. Le rapport affiche uniquement des comptages, pas de données personnelles.
5. Contrôler les durées, l'espace disque et le pic mémoire. L'extraction unitaire évite de charger la collection entière dans PHP, mais le SQL doit encore analyser le JSON global à chaque extraction : sur une très grande base, ce prototype peut être extrêmement lent. Ne pas lancer sur production.
6. Tester une deuxième exécution et une modification de la source suivie de verify (doit échouer). Tester les accents, identifiants avec underscores, doublons, champs inconnus, objets et tableaux vides.

## Avant toute bascule

- Remplacer le prototype d'extraction par une stratégie de lots efficace, testée sur la taille réelle, avec reprise sur interruption et contrôle d'une version/snapshot cohérent.
- Développer les tables métier normalisées, relations et index adaptés aux filtres. Définir les règles de doublons et de références orphelines sans supprimer de données.
- Adapter tous les chemins de lecture/écriture : api/admin.php (écritures globales, ciblées, import CSV, suppressions, réparations), api/mail_campaigns.php (lecture directe admin_state), modules JS (contacts, listes, mots-clés, institutions, décès, documents, calendrier, tâches, historique), exports.
- Prévoir API paginée et chargement différentiel, compatibilité avec tous les champs dynamiques.
- Tester les conflits de collaborateurs, la génération des courriers, la restauration, les permissions et la consommation de mémoire.
- Définir une procédure de retour arrière qui préserve aussi les écritures effectuées APRÈS la bascule. Ne pas simplement remettre une ancienne sauvegarde.
- Ne pas fusionner / déployer comme refonte terminée avant validation.

## Retour arrière de cette phase

Aucun changement de code applicatif ni de source historique. Les tables miroir peuvent rester inutilisées; aucune suppression nécessaire. Les sauvegardes restent hors dépôt et hors web. Pour une future bascule active, le retour arrière doit être conçu séparément.

## Répétition automatique sur données fictives

Voir [la procédure de répétition et de bascule](ROLLOUT.md). Le test local ne modifie ni ne contacte aucune base réelle.
