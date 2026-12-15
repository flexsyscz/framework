# Flexsys Framework (Voyager)

Kostra webové aplikace nad Nette, která integruje vlastní rozšiřující knihovny `flexsyscz/*`.
Slouží jako výchozí projekt pro nové aplikace, ne jako knihovna.
Vydávání verzí (tagy, větve `release/X.Y`) se řídí nadřazeným `../CLAUDE.md`, ostatní pravidla knihoven pro framework neplatí.

## Nová aplikace z kostry

Když uživatel chce z kostry založit novou aplikaci, vzniká **samostatný projekt v novém adresáři**. Kostra (`framework`) se přitom nemění. Ukázkové části (úvodní stránka s popisem frameworku, dashboard s datagridem uživatelů, mock-upy) se odstraní, aby se vzory nemíchaly s produkčním kódem. Nová aplikace začíná s prázdnými stránkami, ale s funkční infrastrukturou (přihlášení, lokalizace, model uživatelů, deploy).

### 1. Upřesnit zadání (odsouhlasí uživatel)

- název aplikace, cílový adresář, popis účelu, autor/licence do `composer.json`;
- jazyky (výchozí `cs_CZ` + `en_US`, enum `App\Model\Languages\Languages`);
- zda zůstává modul Admin, přihlášení a mock-up zapomenutého hesla (implementovat, nebo odstranit);
- zda chce správu uživatelů (pak se z ukázkového datagridu udělá vlastní presenter `Admin:Users`, jinak se smaže);
- porty v `.env` (unikátní vůči ostatním projektům v Dockeru na stroji).

### 2. Kopie bez historie kostry

```sh
mkdir ../<app> && git archive HEAD | tar -x -C ../<app>
cd ../<app> && git init -b main
```

Do nového projektu se nekopíruje `vendor/`, `node_modules/`, `temp/`, `log/`, `.env` ani `config/local.neon` (`git archive` je vynechá samo). Dál se pracuje jen v novém adresáři. Původ si poznamenat (verze kostry z `git describe --tags`), patří do nového `CLAUDE.md`.

### 3. Identita aplikace

- `composer.json`: `name`, `description`, `keywords`, `authors`, `license`; `package.json`: `name`, `version`.
- `.env.example`: `COMPOSE_PROJECT_NAME`, `HTTP_PORT`, `MAILPIT_PORT`, `DB_PORT` (a případně `DB_*`).
- `app/UI/Accessory/Presenters/translations/{cs_CZ,en_US}.neon`: `title`, `footer`, `version` (bez „Flexsys Framework / Voyager").
- `navBar.latte`: `title`/`alt` loga, odkaz na GitHub frameworku pryč, položky menu podle aplikace.
- `www/assets/src/img/` (`logo.svg`, `favicon.ico`, `apple-touch-icon.png`) a `www/favicon.ico`: vlastní, nebo neutrální náhrada; `www/robots.txt` podle záměru.

### 4. Odstranění ukázek

| Co | Úprava |
|---|---|
| `Front:Home` | presenter i `HomeTemplate` zůstávají (výchozí routa, odkazy ze `Sign` a `4xx.latte`); `default.latte` nahradit minimální stránkou, z překladů smazat vše kromě skutečně použitých klíčů |
| `www/assets/src/js/ui/front/home.js`, `sass/ui/home.scss` | smazat, odebrat z `front/_loader.js` a `@import "ui/home"` z `main.scss` |
| `Admin:Dashboard` | zůstává jako prázdná vstupní stránka administrace (výchozí routa modulu), bez `usersDatagrid` a závislosti na `UsersDatagridFactory` |
| `www/assets/src/js/ui/admin/dashboard.js` | smazat a odebrat z `admin/_loader.js`, pokud stránka nemá datagrid; init datagridu (`@flexsyscz/datagrids`) přesunout do modulu stránky, která ho použije |
| `app/UI/Accessory/Datagrids/Users/`, `Forms/UsersFilter/` | smazat, nebo přesunout do vlastní správy uživatelů (bod 1) |
| `Forms/ForgottenPassword/`, `Sign:forgottenPassword` | implementovat skutečný reset, nebo smazat továrnu, šablonu, akci, odkaz v `in.latte` a překlady |
| `bin/initialize.sql` | demo uživatele `demo` nahradit; heslo nikdy necommitovat, hash vygeneruje uživatel (`docker compose exec php php -r 'echo password_hash("…", PASSWORD_DEFAULT);'`) |
Po úpravě nesmí zůstat odkazy na smazané třídy, presentery ani klíče překladů. Kontrola:

```sh
grep -rniE 'voyager|flexsys framework|home-|usersDatagrid|UsersFilter|demo' app config www/assets/src bin readme.md CLAUDE.md
```

(`Flexsyscz\` v `use` a `flexsyscz/*` v závislostech jsou v pořádku, to jsou knihovny.)

### 5. `readme.md` a `CLAUDE.md` nové aplikace

- `readme.md` přepsat celý: název a účel aplikace, požadavky, první spuštění (Docker, `local.neon`, import DB, build assetů), deploy odkazem na `bin/deploy/trigger.sh -h`. Žádná propagace frameworku.
- `CLAUDE.md` vychází z tohoto souboru:
  - nadpis a úvod popisují aplikaci; řádek „Vzniklo z `flexsyscz/framework` vX.Y" (kvůli pozdějšímu převzetí oprav z kostry);
  - **celou sekci „Nová aplikace z kostry" smazat**;
  - věta o vydávání přes `../CLAUDE.md` platí jen pro projekty v adresáři `flexsyscz`, jinak ji nahradit vlastními pravidly (nebo vynechat);
  - aktualizovat porty, strukturu (moduly, presentery) a seznam toho, co v aplikaci zůstalo (např. reset hesla, správa uživatelů);
  - „Testy zatím neexistují" ponechat, dokud se nepřidají;
  - sekce Vývojové prostředí, Deploy, Konvence a Knihovny flexsyscz zůstávají.

### 6. Ověření

```sh
cp .env.example .env    # + config/local.neon podle „První spuštění"
docker compose up -d --build
docker compose exec php composer install
docker compose exec php sh phpstan.sh
npm install && npm run build
docker compose exec -T db mariadb -uapp -papp app < bin/initialize.sql
```

Projít `/`, přihlášení, `/admin/`, neexistující URL (4xx) a přepnutí jazyka; v konzoli prohlížeče žádné chyby `Module … cannot be loaded`. První commit v novém repozitáři až na pokyn uživatele.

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
- `bin/deploy/git-version.sh [--dir <git repo>]` zapíše `version` do kořene projektu (mimo git) ve formátu `<git describe --tags> | <datum commitu>`. `--dir` pro servery, kde je git checkout jinde než aplikace. Soubor čte `App\Core\Version` (služba v `services.neon`), šablony ho mají v `$version` (patička layoutu).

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
