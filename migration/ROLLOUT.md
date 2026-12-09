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
