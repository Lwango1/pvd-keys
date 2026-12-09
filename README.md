# Olive PVD

Application web PHP pour la messagerie privée, les groupes, les pièces jointes
et la consultation de rapports. Les utilisateurs se connectent depuis leur
navigateur; aucun logiciel client n’est requis. Les appels audio/vidéo ne sont
pas inclus.

## Structure

- `web/` : point d’entrée public, API et ressources CSS/JavaScript.
- `config.php` : configuration et accès à la base de données.
- `database/` : schémas SQLite/MariaDB et migration.
- `storage/` : base locale et fichiers téléversés; ne pas publier son contenu.
- `deployment/` : exemples de configuration du serveur.

## Développement local

Prérequis : PHP 8, `pdo_sqlite`, `mbstring` et `fileinfo`.

1. Copier `deployment/server-sqlite.env.example` vers `.env`.
2. Lancer `lancer-serveur-web.bat` sous Windows ou exécuter :

   ```sh
   php -S 127.0.0.1:7380 -t web
   ```

3. Ouvrir <http://127.0.0.1:7380/>.

Le serveur PHP intégré est réservé au développement local, pas à l’hébergement
public. La base et les tables SQLite sont créées au premier lancement.

## Déploiement

Voir [LISEZ-MOI.txt](LISEZ-MOI.txt) et les exemples dans `deployment/`.
Le serveur doit avoir les extensions PHP requises et un accès en écriture à
`storage/`. Pour un site public, configurer Apache avec l’exemple d’Alias,
activer HTTPS et définir `APP_BASE_URL` dans le `.env` du serveur.

Ne publiez jamais le fichier `.env`, les bases SQLite ou les fichiers de
`storage/`. Les règles de `.gitignore` les excluent du dépôt.
