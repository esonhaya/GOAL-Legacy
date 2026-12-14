# GOAL: Legacy

GOAL: Legacy is a browser based football career simulation. Create a player,
play canonical fixtures, follow the match replay, develop through training, and
continue the career across seasons. Career worlds are stored locally as
individual SQLite saves in `game/saves/`.

## Run locally

Requirements: PHP 8.2 or newer with PDO SQLite, Composer, Git, and network
access for the locked Haya Doctor dependency on first setup.

```sh
bash scripts/ci/prepare-path-dependencies.sh
composer install
php -S 127.0.0.1:8080 -t game/public
```

Open <http://127.0.0.1:8080/> and choose **New Career**. The server creates a
separate SQLite database when a career is started; it does not modify other
files in shared Android storage.

## Verify

```sh
composer test
bash scripts/ci/php-syntax.sh
```

The desktop and mobile browser smoke suite is `npm run test:browser` and runs
in the repository's Linux CI environment.

See `MANIFESTO.md` and `docs/` for the simulation principles and technical
guides.
