# Flexsys Framework (Voyager)

Kostra webové aplikace nad Nette, která integruje vlastní rozšiřující knihovny `flexsyscz/*`.
Slouží jako výchozí projekt pro nové aplikace, ne jako knihovna.
Vydávání verzí (tagy, větve `release/X.Y`) se řídí nadřazeným `../CLAUDE.md`, ostatní pravidla knihoven pro framework neplatí.

- PHP 8.4+, Nette 3.x, Latte 3.1, Nextras ORM/DBAL, MariaDB 11.4
- Frontend: Parcel, Bootstrap 5, Sass, Naja (AJAX), nette-forms

## Vývojové prostředí (Docker)

PHP a Composer běží v kontejneru `php`, Node/npm na hostiteli. Porty a verze jsou v `.env` (vzor `.env.example`).

| Služba | Adresa z hostitele | Z kontejneru |
|---|---|---|
| Web (Apache) | http://localhost:8094 | – |
| Adminer | http://localhost:8094/adminer/ | – |
| Mailpit | http://localhost:8039 | `mailpit:1025` |
| MariaDB | `localhost:33075` | `db:3306` |

```sh
docker compose up -d                          # start (--build po změně .docker/)
docker compose exec php composer install
docker compose exec php sh phpstan.sh         # PHPStan, level 6
npm run watch                                 # nebo: npm run build
```

Testy zatím neexistují (`nette/tester` je jen v závislostech).

### První spuštění

1. `cp .env.example .env`
2. Vytvořit `config/local.neon` – připojení k DB, hostitel je `db`, ne `localhost`:
   ```neon
   parameters:
   	database:
   		host: db
   		name: app
   		user: app
   		password: app
   ```
3. `docker compose up -d`, `composer install` v kontejneru, `npm install && npm run build`
4. Import databáze. **Pozor: skript maže a znovu vytváří tabulky.**
   `docker compose exec -T db mariadb -uapp -papp app < bin/initialize.sql`

Lokální přepínače (v gitu ignorované, nikdy nepatří na produkci):

- `config/.debug` – debug režim: buď přesně `true` bez koncového řádku (`printf true > config/.debug`), nebo seznam IP po řádcích. V Dockeru použijte `true`, požadavky nechodí z localhostu.
- `config/.adminer` – pouhá existence souboru zpřístupní Adminer i mimo localhost.

## Deploy (FTP)

Serverová část `www/deploy/runner.php` (bez Nette i vendor/, přes web dostupný jen tento soubor), lokální spouštěč `bin/deploy/trigger.sh` (`-h` = nápověda).

- Runner je vypnutý (404), dokud na serveru neexistuje `config/.deploy` (vzor `config/.deploy.example`): 1. řádek token (min. 32 znaků, `openssl rand -hex 32`), další řádky volitelně povolené IP. Soubor se do FTP deploye nezahrnuje.
- Profil cíle `bin/deploy/<cíl>.env` (vzor `production.env.example`, v gitu ignorovaný): `URL`, `TOKEN`, `INSECURE` (`-k` pro vlastní certifikáty ve vnitřní síti).
- `config/deploy.ini` (v gitu): `[cache] keep[]` – glob vzory relativně k `temp/cache`, které akce `cache`/`after`/`vendor` nesmažou.
- Akce: `status`, `cache`, `before` (údržba → `www/index.php` vrací 503 přes `www/deploy/maintenance.php`, po 30 min se příznak ignoruje, IP z `config/.debug` projdou), `after` (cache + konec údržby), `vendor`.
- `trigger.sh pack` sestaví `temp/deploy/vendor.zip` s `--no-dev` mimo lokální vendor/. Zip se nahraje přes FTP do `temp/deploy/` na serveru, pak akce `vendor` vymění `vendor/`. Samotný `vendor/` se pak přes FTP nenahrává.
- Postup: `pack` → `before` → FTP upload → `vendor` → `after`. Záznam volání v `log/deploy.log`.
- `bin/deploy/db-checker.sh <cíl> [<reference>]` porovná strukturu databáze cíle s lokální (nebo jiným cílem), návratový kód 1 při rozdílech. Obě strany vypíše akce `schema` runneru (lokálně `php www/deploy/runner.php schema`, na cíli přes HTTP), jako jediná spouští aplikaci kvůli připojení k DB. Výpis tvoří `app/Core/Database/Schema/` (MySQL/MariaDB sjednocené, PostgreSQL). `--strict` přidá collation, engine, pořadí sloupců a komentáře, `--ignore-names` porovná indexy a cizí klíče jen podle definice. Vynechání tabulek: `config/deploy.ini` `[db] ignore[]`.
- Sdílené funkce skriptů (profil, HTTP požadavek, PHP/Composer v kontejneru) jsou v `bin/deploy/common.sh`.
- `bin/deploy/git-version.sh [--dir <git repo>]` zapíše `version` do kořene projektu (mimo git) ve formátu `<git describe --tags> | <datum commitu>`. `--dir` pro servery, kde je git checkout jinde než aplikace. Soubor čte `App\Core\Version` (služba v `services.neon`), šablony ho mají v `$version` (patička layoutu, přihlášení).

## Struktura

- `app/Bootstrap.php` – start aplikace, načtení konfigurace v pořadí `local`, `common`, `model`, `services`
- `app/Core/RouterFactory.php` – routy: `/admin/<locale>/…` (modul Admin) a `/<locale>/…` (modul Front)
- `app/Model/<Entity>/` – doménový model
- `app/Security/` – přihlašování; identita se drží přes token v tabulce `user_auth_tokens`
- `app/UI/<Modul>/<Presenter>/` – presenter, šablona, překlady pohromadě (moduly Admin, Front, Error)
- `app/UI/Accessory/` – sdílené: `BasePresenter`, formuláře, datagridy, rozšíření Latte
- `www/` – document root (kořenový `.htaccess` do něj přepisuje), `www/assets/src` zdroje, `www/assets/dist` build

## Konvence

- `declare(strict_types=1)`, odsazení tabulátory, třídy standardně `final`.
- **DI:** třídy `*Mapper`, `*Repository`, `*Facade`, `*Factory`, `*Service` se registrují automaticky (`search` v `config/services.neon`). `Injectable` zapíná inject.
- **Model:** entita má `Entity`, `EntityValues` (readonly), `EntitiesFacade`, `EntitiesMapper`, `EntitiesRepository`. K datům se přistupuje přes fasádu. ID jsou UUID, uživatelé se mažou měkce (`deletedAt`).
- **Presentery:** dědí z `BasePresenter`, mají typovanou šablonu `*Template` (z `BaseTemplate`). Vlastní konstruktor musí volat `parent::__construct()`, jinak se nenačtou výchozí překlady.
- **Oprávnění:** traity z `flexsyscz/security` dodávají `checkPermissions()`, kterou volá `BasePresenter` (např. `AuthenticationRequired`).
- **Formuláře:** továrna `*FormFactory` nad `App\UI\Accessory\Forms\FormFactory` + třída `*FormValues`.
- **Hlášky mimo překlady** (deploy, skripty v `bin/`, nápovědy CLI) vždy anglicky, komentáře v kódu mohou zůstat česky.
- **Překlady:** složka `translations/` vedle třídy s `cs_CZ.neon` a `en_US.neon`, třída používá `TranslatedComponent`. Udržovat oba jazyky; výchozí je čeština. Klíč `!app.…` míří do výchozího jmenného prostoru.
- **JavaScript:** trait `JsScope` předá název presenteru do `data-scope`; modul stránky se registruje v `www/assets/src/js/ui/{front,admin}/_loader.js`.

## Knihovny flexsyscz

Samostatné balíčky, ve `vendor/flexsyscz/` se neupravují.

| Balíček | Účel |
|---|---|
| `application` | základní presenter, šablona a komponenta, `Injectable`, `JsScope` |
| `model` | základ entit a fasád nad Nextras ORM |
| `security` | `LoggedUser`, oprávnění a role |
| `localization` | překlady, panel v Tracy |
| `forms` | továrny formulářů, renderer pro Bootstrap 5 |
| `datagrids` | datagrid (má i npm balíček `@flexsyscz/datagrids`) |
| `flash-messages` | flash zprávy |
| `file-system` | adresáře, assety, nahrávání souborů |
| `date-time` | práce s datem a časem |
