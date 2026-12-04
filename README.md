# SIGPRO

Système de planification, de suivi d'exécution et de rapportage du **PRSEP** (projet financé sur résultats, logique ILD) et du programme sectoriel associé, pour un ministère organisé en directions.

## Métier

- **PTBA** : composantes, indicateurs (ILD / hors ILD), activités et budget par exercice ; import depuis Excel.
- **TDR** : dépôt et circuit de validation paramétrable (direction, coordination, direction exécutive).
- **Suivi financier** : engagements, paiements, DRF numérotées sur tout le projet, report des engagements d'un exercice à l'autre, import du fichier de suivi des DRF.
- **Rapports** : rapports attendus par période et par direction, consolidation, édition en ligne.
- **Carte**, **parc automobile** et **tableau de bord** de pilotage.
- Chaque utilisateur travaille depuis « À traiter » ; des relances quotidiennes partent par e-mail.

Rôles : point focal, directeur central, coordination, directeur exécutif, gestionnaire de parc, lecteur, administrateur.

## Technique

Laravel 12 · Livewire 4 (Volt, Flux) · PostgreSQL 16 / PostGIS · Redis · Reverb (temps réel) · Collabora Online (WOPI) · GeoServer + Leaflet · Pest · Docker.

```bash
cp .env.example .env    # renseigner SIGPRO_ADMIN_PASSWORD et SIGPRO_DEMO_PASSWORD
composer install && npm install && npm run build
php artisan key:generate
DOCKER_UID=$(id -u) DOCKER_GID=$(id -g) docker compose up -d --build
docker compose exec app php artisan migrate --seed
```

Application sur http://localhost:8000, e-mails dans Mailpit (http://localhost:8025). En local, un compte de démo par rôle : `<role>@sigpro.test`.

Tests : `php artisan test` (la CI les exécute sur PostgreSQL). Dans Docker, les variables du conteneur l'emportent sur `phpunit.xml` :
les tests refusent de tourner sur une base dont le nom ne finit pas par `_test`. Commande :

```bash
docker compose exec -e APP_ENV=testing -e DB_DATABASE=sigpro_test -e SESSION_DRIVER=array -e CACHE_STORE=array -e QUEUE_CONNECTION=sync -e MAIL_MAILER=array -e BROADCAST_CONNECTION=null app php artisan test
```

Documentation : [analyse du projet Django](docs/analyse-django.md) · [architecture](docs/architecture-laravel.md) · [déploiement](docs/deploiement.md).
