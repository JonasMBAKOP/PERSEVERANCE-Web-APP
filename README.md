# LA PERSEVERANCE PLUS — Gestion scolaire

Application Laravel de gestion scolaire, adaptée depuis le projet COPTAN.

## Environnement local isolé

- Application Laravel : `http://127.0.0.1:8100`
- Vite (ressources front-end) : `http://127.0.0.1:5174`
- Base MySQL : `perseverance_db`

Ces ports sont volontairement différents de ceux du projet COPTAN afin de pouvoir exécuter les deux applications simultanément.

## Première installation

1. Démarrer MySQL dans WampServer puis créer la base :

```sql
CREATE DATABASE perseverance_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

2. Vérifier `.env` : renseigner les paramètres MySQL si votre compte n'est pas `root` sans mot de passe, puis définir un compte administrateur unique :

```dotenv
INITIAL_ADMIN_EMAIL=admin@perseverance-plus.local
INITIAL_ADMIN_PASSWORD=choisissez-un-mot-de-passe-fort
```

3. Installer le schéma et les données de référence :

```powershell
php artisan config:clear
php artisan migrate --seed
```

4. Lancer le développement :

```powershell
composer run dev
```

Ouvrez ensuite `http://127.0.0.1:8100`.

Cette commande démarre le serveur Laravel, le worker des documents et Vite. Pail n’est pas inclus car il nécessite `pcntl`, indisponible sous Windows. Pour suivre le journal sous Windows, utilisez `Get-Content .\storage\logs\laravel.log -Wait`; lancez `php artisan pail` uniquement dans un environnement où `pcntl` est installé.

## Génération des bulletins, livrets et tableaux d’honneur

Les bulletins et les livrets sont traités dans la queue database pour éviter de garder la requête web ouverte pendant tout le calcul. En production, définir `QUEUE_CONNECTION=database` et `DB_QUEUE_RETRY_AFTER=1860`. En développement, `composer run dev` démarre déjà un worker.

Les tableaux d’honneur sont générés directement dans la requête web, sans worker ni tâche cron. Le nombre d’élèves éligibles (moyenne minimale de 14/20) est calculé avant l’envoi; seuls ces élèves sont rendus en A4 portrait, deux certificats par page.

En production, configurez un processus persistant avec :

```bash
php artisan queue:work database --queue=documents,default --sleep=2 --tries=1 --timeout=1800
```

Si l’hébergement ne permet pas de processus persistants, planifiez cette commande avec `--stop-when-empty` au moyen d’une tâche cron. Sans worker, les tâches restent en attente; la page de suivi l’indique.

## Données de l'établissement

Le seeding ne reprend ni l'adresse, ni les agréments, ni les coordonnées de COPTAN. Après la première connexion, complétez-les depuis **Paramètres** et chargez le logo officiel de LA PERSEVERANCE PLUS.

## À retenir

Ne lancez jamais `migrate:fresh` sur la base COPTAN : cette commande supprime les tables de la base configurée. Vérifiez toujours que `DB_DATABASE=perseverance_db` avant une migration destructive.