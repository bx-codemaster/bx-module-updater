<?php

declare(strict_types=1);

/**
 * Unabhängiger, signierter GitHub-Release-Updater für modified eCommerce.
 *
 * AUFGABE
 * =======
 * Diese Klasse prüft genau ein konfiguriertes GitHub-Repository auf eine neuere
 * Version, speichert die ermittelten Release-Metadaten zwischen und installiert
 * nach einer ausdrücklichen Administratoraktion ein vollständig geprüftes
 * ZIP-Archiv direkt in den Shop. Die Implementierung ist absichtlich unabhängig
 * von MMLC oder einem anderen Verteilserver.
 *
 * Vollständige Vertrauenskette:
 *
 *   GitHub latest release
 *       -> exact ZIP asset for module and semantic version
 *       -> SHA-256 digest of the complete ZIP
 *       -> signed .bx-module-manifest.json
 *       -> SHA-256 digest of every package file
 *       -> allowed-path policy and installation
 *
 * VERTRAG DES RELEASE-PAKETS
 * ==========================
 * Tags müssen semantische Versionen wie v1.2.4 verwenden. Das Release enthält:
 *
 *   <module-name>-<version>.zip
 *   <module-name>-<version>.zip.sha256
 *
 * Das ZIP ist flach aufgebaut und verwendet portable, shoprelative Pfade:
 *
 *   admin/includes/modules/system/example.php
 *   lang/german/modules/system/example.php
 *   media/content/example.php
 *
 * Im Wurzelverzeichnis müssen außerdem enthalten sein:
 *
 *   .bx-module-manifest.json
 *   .bx-module-manifest.sig
 *
 * Das Manifest bindet Modulname, Release-Version und jeden Datei-Hash.
 * Die Signatur ist eine Base64-kodierte, abgesetzte Ed25519-Signatur über die
 * exakten Manifest-Bytes. Beide Dateien werden geprüft, bevor Paketdateien den
 * Shop erreichen.
 *
 * SIGNATUR UND SCHLÜSSELVERWALTUNG
 * ===============================
 * Der öffentliche Ed25519-Schlüssel ist Bereitstellungsinformation und darf mit
 * dem Modul versioniert werden. Er wird als Konstruktoroption public_key
 * übergeben. Der dazugehörige private Schlüssel darf NIEMALS committed, in ein
 * Release kopiert oder in einem Shop installiert werden.
 *
 * Der GitHub-Actions-Workflow liest den privaten Schlüssel aus dem Organisations-
 * oder Repository-Secret BX_RELEASE_SIGNING_KEY und signiert damit das erzeugte
 * Manifest. Ein organisationsweiter Schlüssel kann alle betreuten Repositories
 * signieren.
 *
 * Anforderungen an den öffentlichen Schlüssel:
 * - Base64-Format;
 * - dekodiert exakt 32 Byte.
 *
 * Anforderungen an den privaten Schlüssel:
 * - Base64-Format;
 * - dekodiert exakt 64 Byte;
 * - darf nur sicher lokal/offline oder in GitHub Secrets vorliegen.
 *
 * Die ZIP-Prüfsumme schützt die Transportintegrität. Ed25519 belegt die
 * Authentizität des Pakets gegenüber dem Signaturschlüssel. Wer nur Release-
 * Assets verändert, kann daraus kein installierbares Paket herstellen. Ein
 * kompromittierter GitHub-Maintainer mit Zugriff auf ein CI-Signatursecret
 * bleibt jedoch relevant; Workflow-Rechte, geschützte Umgebungen, Tag-Regeln
 * und verpflichtende Reviewer gehören deshalb zum Sicherheitsmodell.
 *
 * ERFORDERLICHE KONSTRUKTORKONFIGURATION
 * =====================================
 * - owner:              GitHub-Organisation oder Benutzer.
 * - repo:               Name des GitHub-Repositories.
 * - module_name:        Paket-/Release-Präfix; Standard ist repo.
 * - module_prefix:      Großgeschriebener Konfigurationspräfix von modified.
 * - current_version:    Installierte semantische Version.
 * - public_key:          Base64-kodierter öffentlicher Ed25519-Schlüssel, Pflicht.
 * - allowed_paths:       Release-Pfade, die installiert oder entfernt werden dürfen.
 *
 * Optionale Konfiguration:
 * - admin_dir:             Tatsächliches Admin-Verzeichnis; normalerweise DIR_ADMIN.
 * - shop_root:             Shop-Wurzel; Standard ist DIR_FS_CATALOG.
 * - cache_dir:             Zustandsverzeichnis des Updaters.
 * - github_token:          Token für private Repositories; nur an GitHub-API.
 * - cache_ttl_seconds:     Lebensdauer eines erfolgreichen Caches; Standard 1 Stunde.
 * - exclude_paths:         Händlerangepasste Pfade, die nie ersetzt/entfernt werden.
 * - maximum_archive_size
 * - maximum_extracted_size
 * - maximum_manifest_size
 *
 * ABBILDUNG DES ADMIN-VERZEICHNISSES
 * =================================
 * Release-Pfade behalten absichtlich "admin/" als portables, logisches Präfix.
 * Der Updater bildet dieses Präfix auf das bei der modified-Installation gewählte
 * tatsächliche Admin-Verzeichnis ab:
 *
 *   admin/includes/modules/system/example.php
 *       -> admin_1x2y3z/includes/modules/system/example.php
 *
 * Manifest und allowed_paths verwenden deshalb immer "admin/". Katalogpfade wie
 * includes/, lang/ und media/ werden nicht abgebildet. Das Modul sollte DIR_ADMIN
 * als admin_dir übergeben.
 *
 * PRÜF- UND CACHE-VERHALTEN
 * =========================
 * checkForUpdate() ruft /repos/<owner>/<repo>/releases/latest ab. HTTPS, jedes
 * Redirect-Ziel, Release-Version, Asset-Name und die repositoryspezifische
 * Asset-URL werden validiert. Erfolgreiche Metadaten werden gespeichert unter:
 *
 *   <shop_root>/cache/bx_github_updater/<module_name>/release.json
 *
 * Fehler verwenden eine deutlich kürzere Cache-Zeit, damit ein vorübergehender
 * Netzwerkfehler oder ein GitHub-Limit kein Release für 24 Stunden verbirgt.
 * Die Oberfläche darf eine Installation nur anbieten, wenn eine neuere Version,
 * eine ZIP-URL und eine vollständige SHA-256-Prüfsumme vorliegen.
 *
 * INSTALLATIONSABLAUF
 * ===================
 * installLatestUpdate() führt diese Schritte in dieser Reihenfolge aus:
 *
 * 1. Erforderliche Erweiterungen und Konfiguration prüfen.
 * 2. Exklusive, nicht blockierende Sperre pro Modul beziehen.
 * 3. Release-Metadaten neu laden und validieren.
 * 4. Exaktes ZIP unter Redirect-, Protokoll- und Größenbegrenzungen laden.
 * 5. SHA-256-Prüfsumme des vollständigen ZIP prüfen.
 * 6. Einträge auf Pfadmanipulation, absolute Pfade, Links, Duplikate und Größe prüfen.
 * 7. Begrenztes Manifest lesen und Ed25519-Signatur prüfen.
 * 8. Exakte Übereinstimmung von ZIP- und Manifesteinträgen erzwingen.
 * 9. Paketdateien in 64-KiB-Blöcken ins Staging schreiben und hashen.
 * 10. Betroffene Dateien sichern und Rollback-Plan fortlaufend speichern.
 * 11. Nur erlaubte Pfade installieren und logisches Admin-Verzeichnis abbilden.
 * 12. Optionalen, nicht durch das Paket ersetzten Callback ausführen.
 * 13. Installiertes Manifest und Modulversion speichern.
 * 14. Commit-Markierung und Audit-Eintrag schreiben, OPcache invalidieren.
 * 15. Staging erst nach dauerhaft dokumentiertem Commit entfernen.
 *
 * WIEDERHERSTELLUNG UND NEBENLÄUFIGKEIT
 * ======================================
 * Die Sperre verhindert parallele Updates desselben Moduls. Jede geänderte Datei
 * wird vor dem Ersetzen gesichert. Veraltete Dateien werden nur entfernt, wenn
 * sie im vorherigen, erneut verifizierten Manifest stehen und nicht ausgeschlossen
 * sind. Das vorhandene installierte Manifest wird vor Download und Validierung
 * kopiert; außerdem wird sein ursprüngliches Vorhandensein als had_manifest
 * festgehalten. Die Wiederherstellung löscht niemals ein vorhandenes Manifest,
 * sofern die Stage-Metadaten nicht belegen, dass vorher keines existierte.
 *
 * Die Markierung committed.json und die Stage-Metadaten unterscheiden einen
 * unterbrochenen Vorgang von einem bereits abgeschlossenen Update. Eine
 * abgeschlossene Stage wird deshalb bereinigt, ohne installierte Dateien zurück-
 * zuspielen; eine nicht abgeschlossene Stage wird samt Manifest und gespeicherter
 * Version zurückgesetzt. Ein kompakter JSON-Lines-Datensatz wird an
 * update-audit.log angehängt.
 *
 * Eine Datenbanktransaktion kann Dateisystem, MySQL-DDL und PHP-Prozessdauer
 * nicht atomar überspannen. Migrations-Callbacks müssen daher idempotent sein,
 * eigene Transaktionen verwalten und eine frühere Teil-Ausführung tolerieren.
 * Paketmigrationen gehören in den nachfolgenden Request, damit PHP die neu
 * installierte Klassendefinition lädt.
 *
 * SICHERHEITSRICHTLINIE
 * =====================
 * - Ausschließlich HTTPS mit expliziter TLS-Prüfung.
 * - Jedes Redirect-Ziel wird erneut geprüft.
 * - GitHub-Token wird nur an api.github.com gesendet.
 * - Nur exakte, repositoryspezifische Asset-Namen und URLs.
 * - Keine Traversals, absoluten Pfade, Backslashes, Duplikate oder Symlinks.
 * - Keine nicht deklarierten Archiveinträge und keine Schreibvorgänge außerhalb
 *   von allowed_paths.
 * - Dotfiles, Cache-Pfade und sensible Dateien wie configure.php sind gesperrt.
 * - Download-, Entpack- und Manifestgrößen sind begrenzt.
 * - Normale Paketdateien werden gestreamt statt vollständig in den Speicher geladen.
 * - CURLOPT_XFERINFOFUNCTION wird, wo verfügbar, mit Rückfall auf
 *   CURLOPT_PROGRESSFUNCTION verwendet.
 * - public_key ist Pflicht; unsignierte Pakete können nicht installiert werden.
 * - Das lokal gespeicherte Manifest wird vor dem Löschen veralteter Dateien
 *   erneut anhand seiner Signatur verifiziert.
 *
 * VERANTWORTUNG DES AUFRUFERS
 * ===========================
 * Diese Klasse prüft weder modified-Admin-Sitzung noch ACL. Der Aufrufer muss
 * Update-Aktionen auf authentifizierte Administratoren beschränken, schreibende
 * POST-Aktionen gegen CSRF schützen, Release-Texte/URLs vor HTML-Ausgabe maskieren
 * und bei Bedarf einen idempotenten Migrations-Callback bereitstellen. Für
 * produktionskritische Updates wird zusätzlich eine normale Shop-/Datenbanksicherung
 * empfohlen.
 *
 * LAUFZEITANFORDERUNGEN
 * =====================
 * - PHP 8.0 oder neuer.
 * - ext-curl für API-Abfragen und Downloads.
 * - ext-zip für die Archivvalidierung.
 * - ext-sodium für die Ed25519-Signaturprüfung.
 * - modified-Konstanten DIR_FS_CATALOG und TABLE_CONFIGURATION.
 * - modified-Helfer xtc_db_query(), xtc_db_input() und xtc_db_num_rows().
 * - Ein beschreibbares, geschütztes Cache-Verzeichnis.
 * - Ein GitHub-Workflow mit geschütztem Zugriff auf BX_RELEASE_SIGNING_KEY.
 *
 * HINWEIS ZU WINDOWS / XAMPP
 * =========================
 * CLI und Apache können unterschiedliche php.ini-Dateien und Suchpfade laden.
 * Sodium muss deshalb immer über das Web-SAPI geprüft werden. Unter XAMPP lädt
 * Apache C:\xampp\php\php.ini; native Abhängigkeiten können explizite
 * LoadFile-Einträge in httpd-xampp.conf erfordern. Bei von Windows-ASLR
 * betroffenen PHP-Builds müssen opcache.file_cache und
 * opcache.file_cache_fallback wie im Projekt konfiguriert werden. Die Installation
 * setzt eine begrenzte Laufzeit von 300 Sekunden und verwendet ein privates
 * Staging-Verzeichnis mit Modus 0700.
 *
 * @package    BX\Github
 * @author     Axel Benkert <mail@bx-coding.de>
 * @copyright  2026-present BX Coding
 * @license    GNU General Public License, version 2 or later
 * @link       https://github.com/bx-codemaster/bx-block-contacts
 * @since      1.1.0
 * @requires   PHP >= 8.0
 * @requires   ext-curl
 * @requires   ext-zip
 * @requires   ext-sodium
 *
 * @see        https://docs.github.com/en/rest/releases/releases#get-the-latest-release
 */
class BxGithubModuleUpdater
{
    /** @var string Öffentliche Versionskennung der Updater-Implementierung. */
    public const VERSION = '1.3.7';

    /** @var string GitHub-Besitzer bzw. Organisationsname. */
    private string $owner;

    /** @var string Name des GitHub-Repositories. */
    private string $repo;

    /** @var string Paketname und Präfix der erwarteten Release-Assets. */
    private string $moduleName;

    /** @var string Großgeschriebener Präfix der modified-Konfigurationsschlüssel. */
    private string $modulePrefix;

    /** @var string Beim Aufrufer konfigurierte, normalisierte Ist-Version. */
    private string $currentVersion;

    /** @var string Realer, kanonischer absoluter Pfad der Shop-Wurzel. */
    private string $shopRoot;

    /** @var string Shoprelatives, gegen außen verwendetes Admin-Verzeichnis. */
    private string $adminDirectory;

    /** @var string Zustandspfad für Cache, Sperre, Stage, Manifest und Audit-Log. */
    private string $cacheDir;

    /** @var string|null Optionales Token; wird ausschließlich an api.github.com gesendet. */
    private ?string $githubToken;

    /** @var int Lebensdauer erfolgreicher Release-Prüfungen in Sekunden. */
    private int $cacheTtl;

    /** @var int Maximale Größe des komprimierten Release-Archivs in Byte. */
    private int $maximumArchiveSize;

    /** @var int Maximale zulässige Manifestgröße in Byte. */
    private int $maximumManifestSize;

    /** @var int Summe maximal entpackter Paketdaten in Byte. */
    private int $maximumExtractedSize;

    /** @var int Timeout für den Verbindungsaufbau von Update-Prüfungen. */
    private int $checkConnectTimeout;

    /** @var int Gesamttimeout einer Update-Prüfung in Sekunden. */
    private int $checkTimeout;

    /** @var string|null Kanonischer Base64-kodierter Ed25519-Public-Key. */
    private ?string $publicKey;

    /** @var string[] Händlerangepasste Pfade, die weder ersetzt noch gelöscht werden. */
    private array $excludePaths;

    /** @var string[] Positivliste der portablen, beschreibbaren Paketpfade. */
    private array $allowedPaths;

    /** @var string Dateiname des signierten Paketmanifests im ZIP. */
    private const MANIFEST_FILE = '.bx-module-manifest.json';

    /** @var string Dateiname der Base64-kodierten Manifest-Signatur. */
    private const MANIFEST_SIGNATURE_FILE = '.bx-module-manifest.sig';

    /** @var string Cachedatei des letzten Release-Prüfergebnisses. */
    private const CHECK_CACHE_FILE = 'release.json';

    /** @var string Signierte Beschreibung der derzeit installierten Paketdateien. */
    private const INSTALLED_MANIFEST_FILE = 'installed-manifest.json';

    /** @var string Marker, der einen dauerhaft abgeschlossenen Update-Schritt markiert. */
    private const COMMIT_MARKER_FILE = 'committed.json';

    /** @var string Stage-Metadaten zur Wiederherstellung von Version und Manifest. */
    private const STAGE_META_FILE = 'stage-meta.json';

    /** @var string JSON-Lines-Protokolldatei erfolgreicher und fehlgeschlagener Updates. */
    private const AUDIT_LOG_FILE = 'update-audit.log';

    /**
     * Prüft und normalisiert die vollständige Konfiguration eines Modul-Updaters.
     *
     * Die Konfiguration wird einmalig in typisierte Eigenschaften übernommen.
     * Pfade werden auf "/" normalisiert, Versionspräfixe v/V entfernt, Mindestwerte
     * für Limits und Timeouts erzwungen sowie optionale Werte mit sicheren Standards
     * versehen. Repository, Modulname, Präfix, erlaubte Pfade, Shop- und Adminwurzel
     * und der öffentliche Schlüssel werden anschließend strikt validiert.
     *
     * @param array{
     *   owner:string,
     *   repo:string,
     *   module_name?:string,
     *   module_prefix:string,
     *   current_version:string,
     *   public_key:string,
     *   allowed_paths:list<string>,
     *   admin_dir?:string,
     *   shop_root?:string,
     *   cache_dir?:string,
     *   github_token?:string,
     *   cache_ttl_seconds?:int,
     *   exclude_paths?:list<string>,
     *   maximum_archive_size?:int,
     *   maximum_extracted_size?:int,
     *   maximum_manifest_size?:int,
     *   check_connect_timeout?:int,
     *   check_timeout?:int
     * } $config Repository-, Modul-, Pfad-, Grenzwert- und Schlüsseldaten.
     *
     * @throws InvalidArgumentException Bei Pflichtfeldern, unsicheren Namen,
     *         ungültiger SemVer-Version, fehlenden Pfaden, leerer Positivliste
     *         oder falsch codiertem öffentlichem Schlüssel.
     * @sideeffect Löst Shop- und Adminpfade über realpath() auf; verändert keine Dateien.
     */
    public function __construct(array $config)
    {
        $this->owner = trim((string) ($config['owner'] ?? ''));
        $this->repo = trim((string) ($config['repo'] ?? ''));
        $this->moduleName = trim((string) ($config['module_name'] ?? $this->repo));
        $this->modulePrefix = strtoupper(trim((string) ($config['module_prefix'] ?? '')));
        $this->currentVersion = $this->normalizeVersion((string) ($config['current_version'] ?? ''));
        $this->shopRoot = rtrim((string) ($config['shop_root'] ?? DIR_FS_CATALOG), '/\\');
        $configuredAdminDirectory = (string) (
            $config['admin_dir']
            ?? (defined('DIR_ADMIN') ? DIR_ADMIN : 'admin')
        );
        $this->adminDirectory = trim(str_replace('\\', '/', $configuredAdminDirectory), '/');
        $this->cacheDir = rtrim(
            (string) ($config['cache_dir'] ?? ($this->shopRoot . '/cache/bx_github_updater/' . $this->moduleName)),
            '/\\'
        );
        $this->githubToken = !empty($config['github_token']) ? (string) $config['github_token'] : null;
        $this->cacheTtl = max(60, (int) ($config['cache_ttl_seconds'] ?? 3600));
        $this->maximumArchiveSize = max(
            1024 * 1024,
            (int) ($config['maximum_archive_size'] ?? 50 * 1024 * 1024)
        );
        $this->maximumManifestSize = max(10240, (int) ($config['maximum_manifest_size'] ?? 1024 * 1024));
        $this->maximumExtractedSize = max(
            $this->maximumArchiveSize,
            (int) ($config['maximum_extracted_size'] ?? 4 * $this->maximumArchiveSize)
        );
        $this->checkConnectTimeout = max(1, (int) ($config['check_connect_timeout'] ?? 2));
        $this->checkTimeout = max(2, (int) ($config['check_timeout'] ?? 5));
        $publicKey = $config['public_key'] ?? null;
        $this->publicKey = is_string($publicKey) ? trim($publicKey) : '';
        $this->excludePaths = array_map(
            static function (string $path): string {
                return trim(str_replace('\\', '/', $path), '/');
            },
            $config['exclude_paths'] ?? []
        );
        $this->allowedPaths = array_map(
            static function (string $path): string {
                return trim(str_replace('\\', '/', $path), '/');
            },
            $config['allowed_paths'] ?? []
        );

        if ($this->owner === '' || $this->repo === '' || $this->modulePrefix === '') {
            throw new InvalidArgumentException('owner, repo and module_prefix are required.');
        }
        $this->assertSafeRelativePath($this->adminDirectory, 'Admin directory');
        if (
            preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $this->owner) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $this->repo) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $this->moduleName) !== 1
            || preg_match('/^[A-Z0-9_]+$/', $this->modulePrefix) !== 1
        ) {
            throw new InvalidArgumentException('Repository, module name and module prefix contain invalid characters.');
        }
        if (!$this->isValidVersion($this->currentVersion)) {
            throw new InvalidArgumentException('current_version must be a semantic version.');
        }
        foreach ($this->excludePaths as $excludePath) {
            if ($excludePath === '') {
                throw new InvalidArgumentException('exclude_paths must not contain empty paths.');
            }
            $this->assertSafeRelativePath($excludePath, 'Exclusion path');
        }
        foreach ($this->allowedPaths as $allowedPath) {
            if ($allowedPath === '') {
                throw new InvalidArgumentException('allowed_paths must not contain empty paths.');
            }
            $this->assertSafeRelativePath($allowedPath, 'Allowed path');
        }
        if ($this->allowedPaths === []) {
            throw new InvalidArgumentException('At least one allowed_paths entry is required.');
        }
        if (realpath($this->shopRoot) === false) {
            throw new InvalidArgumentException('shop_root does not exist.');
        }
        $this->shopRoot = rtrim((string) realpath($this->shopRoot), '/\\');
        $adminRoot = realpath($this->shopRoot . '/' . $this->adminDirectory);
        if ($adminRoot === false || !is_dir($adminRoot)) {
            throw new InvalidArgumentException('Configured admin directory does not exist.');
        }
        $normalizedAdminRoot = rtrim(str_replace('\\', '/', (string) $adminRoot), '/');
        $normalizedShopRoot = str_replace('\\', '/', $this->shopRoot);
        if (strpos($normalizedAdminRoot, $normalizedShopRoot . '/') !== 0) {
            throw new InvalidArgumentException('Configured admin directory must be inside shop_root.');
        }
        if ($this->publicKey === '') {
            throw new InvalidArgumentException('public_key is required.');
        }
        $decodedPublicKey = base64_decode($this->publicKey, true);
        if (
            $decodedPublicKey === false
            || strlen($decodedPublicKey) !== 32
            || base64_encode($decodedPublicKey) !== $this->publicKey
        ) {
            throw new InvalidArgumentException('public_key must be a base64-encoded Ed25519 public key.');
        }
    }

    /**
     * Ermittelt den neuesten verfügbaren Release- und Update-Status.
     *
     * Solange kein Zwangsabruf verlangt wird und release.json noch gültig ist,
     * wird ausschließlich der lokale Cache gelesen. Fehler-Caches leben höchstens
     * 300 Sekunden; erfolgreiche Ergebnisse verwenden die konfigurierte TTL.
     * Gecachte ZIP- und Webseiten-URLs werden erneut auf GitHub-Zugehörigkeit
     * geprüft, damit auch alter, manipuliert ersetzbarer Cache nicht ungeprüft
     * in die Installation gelangt.
     *
     * @param bool $forceRefresh True, um auch bei gültigem Cache GitHub neu
     *        anzufragen.
     *
     * @return array{has_update:bool,current_version:string,latest_version:string,zip_url:?string,sha256:?string,html_url:?string,body:string,checked_at:int,error:?string}
     *         Normalisierter Status; has_update ist nur bei gültigem ZIP und
     *         tatsächlich neuerer Version wahr.
     *
     * @sideeffect Kann HTTPS-Anfragen, das geschützte Cache-Verzeichnis und
     *             release.json aktualisieren. Cache-Schreibfehler werden als
     *             Statusfehler zurückgegeben, nicht geworfen.
     */
    public function checkForUpdate(bool $forceRefresh = false): array
    {
        if (!$forceRefresh) {
            $cached = $this->getCachedUpdateStatus();
            if (
                $cached !== null
                && (time() - $cached['checked_at']) < (
                    !empty($cached['error']) ? min(300, $this->cacheTtl) : $this->cacheTtl
                )
            ) {
                return $cached;
            }
        }

        $result = $this->loadLatestRelease();
        try {
            $this->writeCache($result);
        } catch (Throwable $exception) {
            $result['error'] = 'Release-Daten konnten nicht gecacht werden.';
        }
        return $result;
    }

    /**
     * Liefert ausschließlich den zuletzt gespeicherten Release-Status.
     *
     * Abgelaufene Einträge werden bewusst ebenfalls zurückgegeben, damit
     * Aufrufer Anzeigen ohne synchronen HTTPS-Abruf aktualisieren können.
     * Fehlende oder strukturell ungültige Cache-Dateien liefern null.
     *
     * @return array{has_update:bool,current_version:string,latest_version:string,zip_url:?string,sha256:?string,html_url:?string,body:string,checked_at:int,error:?string}|null
     */
    public function getCachedUpdateStatus(): ?array
    {
        $cacheFile = $this->cacheFilePath();
        if (!is_file($cacheFile)) {
            return null;
        }

        $cached = json_decode((string) file_get_contents($cacheFile), true);
        if (
            !is_array($cached)
            || !isset($cached['checked_at'], $cached['latest_version'])
        ) {
            return null;
        }

        $latestVersion = $this->normalizeVersion((string) $cached['latest_version']);
        if (!$this->isValidVersion($latestVersion)) {
            return null;
        }

        if (
            !empty($cached['zip_url'])
            && !$this->isExpectedAssetUrl(
                (string) $cached['zip_url'],
                sprintf('%s-%s.zip', $this->moduleName, $latestVersion)
            )
        ) {
            $cached['zip_url'] = null;
            $cached['has_update'] = false;
            $cached['error'] = 'Gecachte ZIP-URL ist nicht gültig.';
        }
        if (!empty($cached['html_url'])) {
            $cached['html_url'] = $this->safeGithubReleaseUrl($cached['html_url']);
        }
        $cached['has_update'] = empty($cached['error'])
            && !empty($cached['zip_url'])
            && $this->isNewer($latestVersion, $this->currentVersion);
        $cached['current_version'] = $this->currentVersion;
        $cached['latest_version'] = $latestVersion;
        $cached['checked_at'] = (int) $cached['checked_at'];

        return array_merge($this->emptyStatus(), $cached);
    }

    /**
     * Installiert das neueste Release vollständig geprüft und mit Rollback.
     *
     * Zunächst werden Sodium, cURL und ZipArchive, das Cache-Verzeichnis und die
     * exklusive Modulsperre geprüft. Verwaiste Stages werden behandelt, der
     * aktuelle Release frisch ermittelt, ZIP und Manifest validiert und erst
     * anschließend werden Dateien mit Sicherung und Rollback-Plan installiert.
     * Der optionale Callback läuft nach den Paketdateien. Er muss idempotent sein
     * und eigene Transaktionen verwalten, weil Datenbank-DDL und Dateisystem nicht
     * atomar zurückgesetzt werden können. Keine Klasse aus dem gerade installierten
     * Paket übergeben: PHP hat die alte Definition im laufenden Request bereits geladen.
     *
     * @param null|callable(string,string):void $migration Optionaler Callback
     *        mit Parametern alte Version und Zielversion.
     *
     * @return array{ok:bool,message:string,version?:string} Installationsstatus.
     *         Auch Rollbackfehler und ein bereits festgeschriebener, nur noch
     *         nicht bereinigter Update-Zustand werden verständlich gemeldet.
     *
     * @sideeffect Sperrt update.lock, führt Netzwerkzugriffe aus, verändert
     *             Shopdateien und Datenbankversion, schreibt Manifest und Audit-Log.
     */
    public function installLatestUpdate(?callable $migration = null): array
    {
        if (!extension_loaded('sodium')) {
            return ['ok' => false, 'message' => 'Die PHP-Erweiterung sodium ist für signierte Updates nicht verfügbar.'];
        }
        if (!extension_loaded('curl')) {
            return ['ok' => false, 'message' => 'Die PHP-Erweiterung cURL ist nicht verfügbar.'];
        }
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'message' => 'Die PHP-Erweiterung ZipArchive ist nicht verfügbar.'];
        }

        try {
            $this->protectCacheDirectory();
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => 'Das Update-Verzeichnis konnte nicht vorbereitet werden.'];
        }
        $lockHandle = fopen($this->cacheDir . '/update.lock', 'c');
        if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($lockHandle)) {
                fclose($lockHandle);
            }
            return ['ok' => false, 'message' => 'Für dieses Modul läuft bereits ein Update.'];
        }

        $stageDir = '';
        try {
            $this->recoverStaleStages();
            set_time_limit(300);
            ignore_user_abort(true);
            $status = $this->checkForUpdate(true);
            if ($status['error'] !== null) {
                return ['ok' => false, 'message' => 'Update-Prüfung fehlgeschlagen: ' . $status['error']];
            }
            if (!$status['has_update']) {
                return ['ok' => false, 'message' => 'Es ist kein neueres Release verfügbar.'];
            }
            if (empty($status['zip_url']) || empty($status['sha256'])) {
                return [
                    'ok' => false,
                    'message' => 'Das Release enthält kein gültiges Modularchiv mit SHA-256-Prüfsumme.',
                ];
            }

            $stageDir = $this->cacheDir . '/stage-' . bin2hex(random_bytes(8));
            $extractDir = $stageDir . '/extracted';
            $zipFile = $stageDir . '/release.zip';
            $this->ensureDirectory($extractDir, 0700);

            $installedManifestPath = $this->cacheDir . '/' . self::INSTALLED_MANIFEST_FILE;
            $previousManifestPath = $stageDir . '/previous-installed-manifest.json';
            $hadInstalledManifest = is_file($installedManifestPath);
            if ($hadInstalledManifest && !copy($installedManifestPath, $previousManifestPath)) {
                throw new RuntimeException('Das vorhandene Modulmanifest konnte nicht gesichert werden.');
            }
            $this->writeJsonAtomically($stageDir . '/' . self::STAGE_META_FILE, [
                'from_version' => $this->currentVersion,
                'version' => $status['latest_version'],
                'had_manifest' => $hadInstalledManifest,
            ]);

            $this->downloadFile($status['zip_url'], $zipFile);
            $actualHash = strtolower((string) hash_file('sha256', $zipFile));
            if ($actualHash === '' || !hash_equals((string) $status['sha256'], $actualHash)) {
                throw new RuntimeException('SHA-256-Prüfsumme stimmt nicht überein.');
            }

            $manifest = $this->readAndValidateArchive(
                $zipFile,
                $extractDir,
                $this->moduleName,
                $status['latest_version']
            );
            $this->writeJsonAtomically($stageDir . '/' . self::STAGE_META_FILE, [
                'from_version' => $this->currentVersion,
                'version' => $status['latest_version'],
                'had_manifest' => $hadInstalledManifest,
                'zip_sha256' => (string) $status['sha256'],
                'manifest_sha256' => hash('sha256', $manifest['manifest_json']),
            ]);
            $changedFiles = $this->applyPackage($extractDir, $manifest, $stageDir);

            if ($migration !== null) {
                $migration($this->currentVersion, $status['latest_version']);
            }

            $this->writeJsonAtomically(
                $installedManifestPath,
                [
                    'manifest' => $manifest,
                    'raw' => $manifest['manifest_json'],
                    'signature' => $manifest['manifest_signature'],
                ]
            );
            $this->setInstalledVersion($status['latest_version']);
            $this->currentVersion = $status['latest_version'];
            $this->writeJsonAtomically($stageDir . '/' . self::COMMIT_MARKER_FILE, [
                'version' => $status['latest_version'],
                'zip_sha256' => (string) $status['sha256'],
                'committed_at' => time(),
            ]);
            $this->markStageCommitted($stageDir);
            $this->removePath($this->cacheFilePath());
            $this->writeAuditEntry(true, $this->currentVersion, (string) $status['sha256'], $changedFiles);

            return [
                'ok' => true,
                'message' => sprintf(
                    'Update auf Version %s erfolgreich (%d Dateien geändert).',
                    $status['latest_version'],
                    $changedFiles
                ),
                'version' => $status['latest_version'],
            ];
        } catch (Throwable $exception) {
            $rollbackErrors = [];
            $committed = $stageDir !== '' && $this->isCommittedStage($stageDir);
            if (!$committed && $stageDir !== '') {
                $rollbackErrors = $this->rollback($stageDir);
                $rollbackErrors = array_merge($rollbackErrors, $this->restoreStageMetadata($stageDir));
            }
            $message = $exception->getMessage();
            if ($rollbackErrors !== []) {
                $message .= ' Rollback unvollständig: ' . implode(' ', $rollbackErrors);
            }
            if (!$committed) {
                $this->writeAuditEntry(
                    false,
                    $this->getLatestVersionFromMeta($stageDir),
                    '',
                    0,
                    $message
                );
            }
            if ($committed) {
                $this->writeAuditEntry(
                    true,
                    $this->getLatestVersionFromMeta($stageDir),
                    '',
                    0,
                    'Commit abgeschlossen; Cleanup ergab einen Fehler.'
                );
                return [
                    'ok' => true,
                    'message' => 'Update abgeschlossen. Die temporäre Bereinigung wird beim nächsten Lauf fortgesetzt.',
                    'version' => $this->getLatestVersionFromMeta($stageDir),
                ];
            }
            return ['ok' => false, 'message' => $message];
        } finally {
            if ($stageDir !== '' && $this->isCommittedStage($stageDir)) {
                $this->removeStageAfterCommit($stageDir);
            } elseif ($stageDir !== '') {
                $this->removeTree($stageDir);
            }
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    }

    /**
     * Lädt und validiert die Metadaten des neuesten GitHub-Releases.
     *
     * Die GitHub-REST-API wird über den für owner/repo konfigurierten Endpoint
     * angesprochen. Aus dem Tag wird eine SemVer-Version normalisiert. Anschließend
     * werden exakt die Asset-Namen <modul>-<version>.zip und .zip.sha256 gesucht.
     * Eine von GitHub mitgelieferte sha256:-Digest-Angabe wird bevorzugt; andernfalls
     * wird das Prüfsummen-Asset separat geladen und nach einem 64-stelligen Hash
     * durchsucht. Asset-URLs werden auf das konfigurierte Repository beschränkt.
     *
     * @return array{has_update:bool,current_version:string,latest_version:string,zip_url:?string,sha256:?string,html_url:?string,body:string,checked_at:int,error:?string}
     *         Normalisierter Release-Status. Bei API- oder Inhaltsfehlern bleibt
     *         has_update false und error enthält die nutzerbezogene Ursache.
     *
     * @sideeffect Führt HTTPS-Anfragen an api.github.com aus.
     */
    private function loadLatestRelease(): array
    {
        if (!extension_loaded('curl')) {
            return $this->emptyStatus('Die PHP-Erweiterung cURL ist nicht verfügbar.');
        }

        $url = sprintf(
            'https://api.github.com/repos/%s/%s/releases/latest',
            rawurlencode($this->owner),
            rawurlencode($this->repo)
        );
        try {
            $response = $this->request($url, 'application/vnd.github+json');
        } catch (Throwable $exception) {
            return $this->emptyStatus($exception->getMessage());
        }

        $release = json_decode($response, true);
        if (!is_array($release) || empty($release['tag_name'])) {
            return $this->emptyStatus('GitHub lieferte keine gültige Release-Antwort.');
        }

        $latestVersion = $this->normalizeVersion((string) $release['tag_name']);
        if (!$this->isValidVersion($latestVersion)) {
            return $this->emptyStatus('Der neueste GitHub-Tag ist keine SemVer-Version.');
        }

        $expectedZipName = sprintf('%s-%s.zip', $this->moduleName, $latestVersion);
        $expectedShaName = $expectedZipName . '.sha256';
        $zipUrl = null;
        $shaAssetUrl = null;
        $sha256 = null;
        foreach ((array) ($release['assets'] ?? []) as $asset) {
            if (!is_array($asset)) {
                continue;
            }
            $name = (string) ($asset['name'] ?? '');
            $assetUrl = (string) ($asset['url'] ?? $asset['browser_download_url'] ?? '');
            if ($name === $expectedZipName) {
                if (!$this->isExpectedAssetUrl($assetUrl, $expectedZipName)) {
                    return $this->emptyStatus('Release-ZIP gehört nicht zum erwarteten Repository.');
                }
                $zipUrl = $assetUrl;
                $digest = (string) ($asset['digest'] ?? '');
                if (preg_match('/^sha256:([a-f0-9]{64})$/i', $digest, $match)) {
                    $sha256 = strtolower($match[1]);
                }
            } elseif ($name === $expectedShaName) {
                if (!$this->isExpectedAssetUrl($assetUrl, $expectedShaName)) {
                    return $this->emptyStatus('Prüfsummen-Asset gehört nicht zum erwarteten Repository.');
                }
                $shaAssetUrl = $assetUrl;
            }
        }

        if ($sha256 === null && $shaAssetUrl !== null) {
            try {
                $checksumContent = $this->request($shaAssetUrl, 'application/octet-stream');
                if (preg_match('/\b([a-f0-9]{64})\b/i', $checksumContent, $match)) {
                    $sha256 = strtolower($match[1]);
                }
            } catch (Throwable $exception) {
                return $this->emptyStatus(
                    'Prüfsummendatei konnte nicht geladen werden: ' . $exception->getMessage(),
                    $latestVersion
                );
            }
        }

        return [
            'has_update' => $this->isNewer($latestVersion, $this->currentVersion),
            'current_version' => $this->currentVersion,
            'latest_version' => $latestVersion,
            'zip_url' => $zipUrl,
            'sha256' => $sha256,
            'html_url' => $this->safeGithubReleaseUrl($release['html_url'] ?? null),
            'body' => isset($release['body']) ? (string) $release['body'] : '',
            'checked_at' => time(),
            'error' => null,
        ];
    }

    /**
     * Prüft ein ZIP vollständig, verifiziert das Manifest und entpackt Paketdateien.
     *
     * Jeder Archiveintrag wird auf sichere relative Pfade, Symlinks, Duplikate und
     * die konfigurierte Gesamtgröße untersucht. Das Manifest und seine Signatur
     * müssen im Wurzelverzeichnis liegen und Größenlimits einhalten. Nach erfolgreicher
     * Ed25519-Prüfung müssen Modul, Version und Dateiliste exakt passen: Das Archiv
     * darf keine zusätzliche reguläre Datei enthalten. Jede Manifestdatei wird dann
     * gestreamt entpackt, während zugleich Größe und SHA-256-Hash geprüft werden.
     *
     * @param string $zipFile Vollständiger Pfad zum bereits per ZIP-Hash geprüften Archiv.
     * @param string $extractDir Privates Zielverzeichnis für verifizierte Paketdateien.
     * @param string $moduleName Erwartete Modulkennung aus der Konfiguration.
     * @param string $version Erwartete Release-Version aus GitHub.
     *
     * @return array{
     *   module:string,
     *   version:string,
     *   files:array<string,string>,
     *   manifest_json:string,
     *   manifest_signature:string
     * } Verifiziertes Manifest einschließlich Originalbytes für spätere Speicherung.
     *
     * @throws RuntimeException Bei unsicherem ZIP, ungültiger Signatur, Abweichungen
     *         zwischen Manifest und Archiv, Größenüberschreitung oder Hashfehler.
     * @sideeffect Schreibt verifizierte Paketdateien in das Staging-Verzeichnis.
     */
    private function readAndValidateArchive(
        string $zipFile,
        string $extractDir,
        string $moduleName,
        string $version
    ): array {
        $zip = new ZipArchive();
        $result = $zip->open($zipFile);
        if ($result !== true) {
            throw new RuntimeException('Das ZIP-Archiv konnte nicht geöffnet werden.');
        }

        $regularFiles = [];
        $uncompressedSize = 0;
        try {
            if ($zip->numFiles > 10000) {
                throw new RuntimeException('Das Release enthält zu viele Dateien.');
            }

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = str_replace('\\', '/', (string) $zip->getNameIndex($index));
                $this->assertSafeRelativePath($name, 'ZIP-Eintrag');

                $unixAttributes = 0;
                $operatingSystem = 0;
                if (
                    method_exists($zip, 'getExternalAttributesIndex')
                    && $zip->getExternalAttributesIndex($index, $operatingSystem, $unixAttributes)
                    && $operatingSystem === 3
                    && ((($unixAttributes >> 16) & 0170000) === 0120000)
                ) {
                    throw new RuntimeException('Symbolische Links im Release sind nicht erlaubt.');
                }

                if (substr($name, -1) !== '/') {
                    $stat = $zip->statIndex($index);
                    $uncompressedSize += (int) ($stat['size'] ?? 0);
                    if ($uncompressedSize > $this->maximumExtractedSize) {
                        throw new RuntimeException('Das entpackte Release ist zu groß.');
                    }
                    if (isset($regularFiles[$name])) {
                        throw new RuntimeException('Das Release enthält doppelte Dateieinträge: ' . $name);
                    }
                    $regularFiles[$name] = true;
                }
            }

            if (!isset($regularFiles[self::MANIFEST_FILE])) {
                throw new RuntimeException('Das Release enthält kein Modulmanifest.');
            }

            $manifestStat = $zip->statName(self::MANIFEST_FILE);
            if (
                !is_array($manifestStat)
                || (int) ($manifestStat['size'] ?? -1) <= 0
                || (int) $manifestStat['size'] > $this->maximumManifestSize
            ) {
                throw new RuntimeException('Das Modulmanifest ist ungültig oder zu groß.');
            }
            $manifestContent = $zip->getFromName(self::MANIFEST_FILE);
            if (!is_string($manifestContent) || strlen($manifestContent) !== (int) $manifestStat['size']) {
                throw new RuntimeException('Das Modulmanifest ist ungültig oder zu groß.');
            }
            $signatureStat = $zip->statName(self::MANIFEST_SIGNATURE_FILE);
            if (
                !is_array($signatureStat)
                || (int) ($signatureStat['size'] ?? -1) <= 0
                || (int) $signatureStat['size'] > 256
            ) {
                throw new RuntimeException('Die Manifest-Signatur fehlt oder ist zu groß.');
            }
            $signatureContent = $zip->getFromName(self::MANIFEST_SIGNATURE_FILE);
            if (!is_string($signatureContent) || strlen($signatureContent) !== (int) $signatureStat['size']) {
                throw new RuntimeException('Die Manifest-Signatur fehlt.');
            }
            $signature = trim($signatureContent);
            if (!$this->verifyManifestSignature($manifestContent, $signature)) {
                throw new RuntimeException('Die Manifest-Signatur ist ungültig.');
            }
            $manifestData = json_decode($manifestContent, true);
            if (
                !is_array($manifestData)
                || ($manifestData['module'] ?? '') !== $moduleName
                || ($manifestData['version'] ?? '') !== $version
                || !is_array($manifestData['files'] ?? null)
            ) {
                throw new RuntimeException('Das Modulmanifest ist ungültig.');
            }

            $files = [];
            $expectedArchiveFiles = [self::MANIFEST_FILE => true];
            $expectedArchiveFiles[self::MANIFEST_SIGNATURE_FILE] = true;
            foreach ($manifestData['files'] as $path => $hash) {
                if (!is_string($path) || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/i', $hash)) {
                    throw new RuntimeException('Das Modulmanifest enthält ungültige Dateieinträge.');
                }
                $this->assertSafeRelativePath($path, 'Manifestpfad');
                if (!$this->isAllowed($path)) {
                    throw new RuntimeException('Manifestpfad ist für dieses Modul nicht erlaubt: ' . $path);
                }
                if (!isset($regularFiles[$path])) {
                    throw new RuntimeException('Manifestdatei fehlt im Release: ' . $path);
                }
                $files[$path] = strtolower($hash);
                $expectedArchiveFiles[$path] = true;
            }
            if (count(array_diff_key($regularFiles, $expectedArchiveFiles)) > 0) {
                throw new RuntimeException('Das Release enthält Dateien, die nicht im Manifest aufgeführt sind.');
            }

            foreach ($files as $path => $hash) {
                $entryIndex = $zip->locateName($path);
                if ($entryIndex === false) {
                    throw new RuntimeException('Manifestdatei fehlt im Release: ' . $path);
                }
                $filePath = $extractDir . '/' . $path;
                $this->ensureDirectory(dirname($filePath));
                $source = $zip->getStream($path);
                $destination = fopen($filePath, 'wb');
                if (!is_resource($source) || $destination === false) {
                    if (is_resource($source)) {
                        fclose($source);
                    }
                    if (is_resource($destination)) {
                        fclose($destination);
                    }
                    throw new RuntimeException('Dateistream konnte nicht geöffnet werden: ' . $path);
                }

                $hashContext = hash_init('sha256');
                $writtenBytes = 0;
                $expectedBytes = (int) ($zip->statIndex($entryIndex)['size'] ?? -1);
                while (!feof($source)) {
                    $chunk = fread($source, 65536);
                    if ($chunk === false) {
                        fclose($source);
                        fclose($destination);
                        throw new RuntimeException('Datei konnte nicht aus dem Archiv gelesen werden: ' . $path);
                    }
                    if ($chunk === '') {
                        continue;
                    }
                    hash_update($hashContext, $chunk);
                    $chunkLength = strlen($chunk);
                    if (fwrite($destination, $chunk) !== $chunkLength) {
                        fclose($source);
                        fclose($destination);
                        throw new RuntimeException(
                            'Datei konnte nicht im Staging-Verzeichnis gespeichert werden: ' . $path
                        );
                    }
                    $writtenBytes += $chunkLength;
                    if ($writtenBytes > $expectedBytes) {
                        fclose($source);
                        fclose($destination);
                        @unlink($filePath);
                        throw new RuntimeException('Archivdatei ist größer als deklariert: ' . $path);
                    }
                }
                fclose($source);
                fclose($destination);

                if (
                    $writtenBytes !== $expectedBytes
                    || !hash_equals($hash, hash_final($hashContext))
                ) {
                    @unlink($filePath);
                    throw new RuntimeException('Dateiprüfsumme im Release ist ungültig: ' . $path);
                }
            }

            return [
                'module' => $moduleName,
                'version' => $version,
                'files' => $files,
                'manifest_json' => $manifestContent,
                'manifest_signature' => $signature,
            ];
        } finally {
            $zip->close();
        }
    }

    /**
     * Prüft eine abgesetzte Ed25519-Signatur über die exakten Manifest-Bytes.
     *
     * Öffentlicher Schlüssel und Signatur müssen jeweils striktes Base64 enthalten
     * und nach dem Dekodieren exakt den von libsodium erwarteten Byte-Längen
     * entsprechen. Es findet keinerlei JSON-Neukodierung statt, da bereits
     * whitespace-neutrale Änderungen die Signatur ungültig machen würden.
     *
     * @param string $manifest Unveränderte Rohbytes der Manifestdatei.
     * @param string $signature Base64-kodierte abgesetzte Ed25519-Signatur.
     *
     * @return bool True nur bei vorhandener Sodium-Erweiterung, gültigen Längen
     *         und positiv verifizierter Signatur.
     */
    private function verifyManifestSignature(string $manifest, string $signature): bool
    {
        if (!extension_loaded('sodium')) {
            return false;
        }
        $publicKey = base64_decode($this->publicKey, true);
        $decodedSignature = base64_decode(trim($signature), true);
        return is_string($publicKey)
            && strlen($publicKey) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            && is_string($decodedSignature)
            && strlen($decodedSignature) === SODIUM_CRYPTO_SIGN_BYTES
            && sodium_crypto_sign_verify_detached($decodedSignature, $manifest, $publicKey);
    }

    /**
     * Wendet ein vollständig verifiziertes Paket auf den Shop an.
     *
     * Zuerst werden ausschließlich erlaubte und nicht ausgeschlossene Dateien aus
     * dem zuvor installierten Manifest entfernt, wenn sie im neuen Paket fehlen.
     * Danach werden neue oder geänderte Dateien Zielverzeichnis für Zielverzeichnis
     * in den realen Shop kopiert. Vor jeder ersten Änderung wird der bisherige
     * Zustand gesichert und rollback.json atomar aktualisiert. Unveränderte Dateien
     * anhand des bekannten Manifest-Hashes werden übersprungen.
     *
     * @param string $extractDir Staging-Verzeichnis mit bereits gehashten Release-Dateien.
     * @param array{module:string,version:string,files:array<string,string>} $manifest
     *        Verifiziertes Manifest des Zielzustands.
     * @param string $stageDir Aktive Stage für Sicherungen und Rollback-Plan.
     *
     * @return int Anzahl der tatsächlich installierten, ersetzten oder entfernten Dateien.
     *
     * @throws RuntimeException Bei unsicheren Zielen, Kopierfehlern oder verbotenen
     *         symbolischen Links.
     * @sideeffect Ändert Shopdateien; erstellt Backups und aktualisiert rollback.json.
     */
    private function applyPackage(string $extractDir, array $manifest, string $stageDir): int
    {
        $backupDir = $stageDir . '/backup';
        $this->ensureDirectory($backupDir);
        $rollbackPlan = [];
        $rollbackIndex = [];
        $changedFiles = 0;

        try {
            $oldManifest = $this->readInstalledManifest();
            $oldFiles = $oldManifest['files'] ?? [];

            foreach (array_keys($oldFiles) as $oldPath) {
                if (
                    !isset($manifest['files'][$oldPath])
                    && $this->isAllowed((string) $oldPath)
                    && !$this->isExcluded((string) $oldPath)
                ) {
                    $target = $this->safeTargetPath($oldPath);
                    $this->backupTarget(
                        $target,
                        $oldPath,
                        $backupDir,
                        $rollbackPlan,
                        $rollbackIndex,
                        $stageDir . '/rollback.json'
                    );
                    if (is_file($target) || is_link($target)) {
                        if (!unlink($target)) {
                            throw new RuntimeException('Veraltete Datei konnte nicht entfernt werden: ' . $oldPath);
                        }
                        $changedFiles++;
                    }
                }
            }

            foreach ($manifest['files'] as $path => $hash) {
                if ($this->isExcluded($path)) {
                    continue;
                }
                $source = $extractDir . '/' . $path;
                $target = $this->safeTargetPath($path);
                if (is_link($target)) {
                    throw new RuntimeException('Symbolische Updateziele sind nicht erlaubt: ' . $path);
                }
                if (is_file($target) && hash_file('sha256', $target) === $hash) {
                    continue;
                }

                $this->recordTargetDirectories(
                    dirname($path),
                    $rollbackPlan,
                    $rollbackIndex,
                    $stageDir . '/rollback.json'
                );
                $this->backupTarget(
                    $target,
                    $path,
                    $backupDir,
                    $rollbackPlan,
                    $rollbackIndex,
                    $stageDir . '/rollback.json'
                );
                $temporaryTarget = $target . '.bx-update-' . bin2hex(random_bytes(4));
                if (!copy($source, $temporaryTarget)) {
                    throw new RuntimeException('Datei konnte nicht vorbereitet werden: ' . $path);
                }
                $temporaryHash = hash_file('sha256', $temporaryTarget);
                if (!is_string($temporaryHash) || !hash_equals($hash, $temporaryHash)) {
                    @unlink($temporaryTarget);
                    throw new RuntimeException('Vorbereitete Datei wurde verändert: ' . $path);
                }
                if (!rename($temporaryTarget, $target)) {
                    if (is_file($target) && !unlink($target)) {
                        @unlink($temporaryTarget);
                        throw new RuntimeException('Vorhandene Datei konnte nicht ersetzt werden: ' . $path);
                    }
                    if (!rename($temporaryTarget, $target)) {
                        @unlink($temporaryTarget);
                        throw new RuntimeException('Datei konnte nicht installiert werden: ' . $path);
                    }
                }
                if (function_exists('opcache_invalidate')) {
                    @opcache_invalidate($target, true);
                }
                $changedFiles++;
            }

            $this->writeJsonAtomically($stageDir . '/rollback.json', $rollbackPlan);
        } catch (Throwable $exception) {
            $this->writeJsonAtomically($stageDir . '/rollback.json', $rollbackPlan);
            throw $exception;
        }

        return $changedFiles;
    }

    /**
     * Setzt Dateisystemänderungen anhand des persistenten Rollback-Plans zurück.
     *
     * Der Plan wird in umgekehrter Reihenfolge abgearbeitet. Für Verzeichnisse
     * wird nur eine leere, erlaubte Neuanlage entfernt. Für Dateien wird abhängig
     * vom ursprünglichen Zustand entweder die vorhandene Sicherungskopie
     * wiederhergestellt oder eine neu hinzugefügte Datei gelöscht. Jeder
     * Eintrag wird unmittelbar vor Nutzung erneut gegen Positivliste, Ausschlüsse
     * und sichere Zielpfade validiert.
     *
     * @param string $stageDir Stage mit rollback.json und Sicherungsdateien.
     *
     * @return list<string> Fehlermeldungen pro nicht wiederherstellbarem Eintrag;
     *         ein leeres Array signalisiert einen vollständigen Rollback.
     *
     * @sideeffect Stellt Shopdateien wieder her oder entfernt neu angelegte Ziele.
     */
    private function rollback(string $stageDir): array
    {
        $planPath = $stageDir . '/rollback.json';
        $backupDir = $stageDir . '/backup';
        if (!is_file($planPath)) {
            return [];
        }
        $plan = json_decode((string) file_get_contents($planPath), true);
        if (!is_array($plan)) {
            return ['Rollback-Plan konnte nicht gelesen werden.'];
        }
        $errors = [];
        foreach (array_reverse($plan) as $entry) {
            if (!is_array($entry) || empty($entry['path'])) {
                continue;
            }
            try {
                $path = (string) $entry['path'];
                $isDirectory = ($entry['type'] ?? 'file') === 'directory';
                if (
                    ($isDirectory ? !$this->isAllowedDirectory($path) : !$this->isAllowed($path))
                    || $this->isExcluded($path)
                ) {
                    throw new RuntimeException('Rollback-Pfad ist nicht erlaubt: ' . $path);
                }
                if ($isDirectory) {
                    @rmdir($this->safeTargetPath($path));
                    continue;
                }
                $target = $this->safeTargetPath($path);
                if (!empty($entry['existed'])) {
                    $this->ensureDirectory(dirname($target));
                    $backupName = (string) ($entry['backup'] ?? '');
                    if (preg_match('/^[a-f0-9]{16}$/', $backupName) !== 1) {
                        throw new RuntimeException('Sicherungsdateiname ist ungültig.');
                    }
                    $backup = $backupDir . '/' . $backupName;
                    if (is_file($backup)) {
                        if (is_file($target)) {
                            if (!unlink($target)) {
                                throw new RuntimeException('Zieldatei konnte nicht ersetzt werden.');
                            }
                        }
                        if (!copy($backup, $target)) {
                            throw new RuntimeException('Sicherung konnte nicht wiederhergestellt werden.');
                        }
                    } else {
                        throw new RuntimeException('Sicherungsdatei fehlt.');
                    }
                } elseif (is_file($target) || is_link($target)) {
                    if (!unlink($target)) {
                        throw new RuntimeException('Neue Datei konnte nicht entfernt werden.');
                    }
                }
            } catch (Throwable $rollbackException) {
                $errors[] = (string) $entry['path'] . ': ' . $rollbackException->getMessage();
            }
        }
        return $errors;
    }

    /**
     * Sichert den Ausgangszustand einer Zieldatei und erweitert den Rollback-Plan.
     *
     * Ein Eintrag pro relativem Pfad genügt, auch wenn die Datei im Ablauf mehrfach
     * betroffen wäre. Für vorhandene normale Dateien wird eine Kopie mit zufälligem
     * 16-stelligem Hex-Namen erstellt. Der Plan dokumentiert stets, ob das Ziel
     * ursprünglich existierte, und wird vor jeder weiteren Änderung atomar
     * gespeichert.
     *
     * @param string $target Absoluter, bereits abgebildeter Zielpfad.
     * @param string $relativePath Portabler Manifestpfad als Plan- und Indexschlüssel.
     * @param string $backupDir Verzeichnis der aktuellen Stage für Sicherungskopien.
     * @param array<int,array<string,mixed>> $rollbackPlan Referenz auf den Plan.
     * @param array<string,int> $rollbackIndex Referenz auf bereits erfasste Pfade.
     * @param string $rollbackPlanPath Persistenter JSON-Pfad des Rollback-Plans.
     *
     * @throws RuntimeException Bei Symlink, Kopierfehler oder fehlerhaftem Schreiben.
     * @sideeffect Schreibt Sicherungsdatei und rollback.json.
     */
    private function backupTarget(
        string $target,
        string $relativePath,
        string $backupDir,
        array &$rollbackPlan,
        array &$rollbackIndex,
        string $rollbackPlanPath
    ): void
    {
        if (isset($rollbackIndex[$relativePath])) {
            return;
        }

        if (is_link($target)) {
            throw new RuntimeException('Symbolische Datei kann nicht gesichert werden: ' . $relativePath);
        }
        $exists = is_file($target);
        $backup = bin2hex(random_bytes(8));
        if ($exists) {
            $this->ensureDirectory($backupDir);
            if (!copy($target, $backupDir . '/' . $backup)) {
                throw new RuntimeException('Sicherung der vorhandenen Datei fehlgeschlagen: ' . $relativePath);
            }
        }
        $rollbackPlan[] = [
            'path' => $relativePath,
            'existed' => $exists,
            'backup' => $backup,
        ];
        $rollbackIndex[$relativePath] = count($rollbackPlan) - 1;
        $this->writeJsonAtomically($rollbackPlanPath, $rollbackPlan);
    }

    /**
     * Legt fehlende Zielverzeichnisse an und protokolliert sie für den Rollback.
     *
     * Der relative Verzeichnispfad wird Segment für Segment geprüft. Bereits
     * vorhandene echte Verzeichnisse bleiben unberührt; Dateien oder Links an
     * einer Verzeichnisposition werden abgelehnt. Nur neu erzeugte Verzeichnisse
     * erhalten einen directory-Eintrag im Rollback-Plan.
     *
     * @param string $relativeDirectory Portabler Verzeichnispfad aus dem Paket.
     * @param array<int,array<string,mixed>> $rollbackPlan Referenz auf den Plan.
     * @param array<string,int> $rollbackIndex Referenz zur Duplikaterkennung.
     * @param string $rollbackPlanPath Persistenter Pfad des Rollback-Plans.
     *
     * @sideeffect Erzeugt Verzeichnisse und aktualisiert rollback.json.
     */
    private function recordTargetDirectories(
        string $relativeDirectory,
        array &$rollbackPlan,
        array &$rollbackIndex,
        string $rollbackPlanPath
    ): void {
        if ($relativeDirectory === '.' || $relativeDirectory === '') {
            return;
        }
        $current = '';
        foreach (explode('/', $relativeDirectory) as $segment) {
            $current = $current === '' ? $segment : $current . '/' . $segment;
            $target = $this->safeTargetPath($current);
            if (is_dir($target)) {
                continue;
            }
            if (file_exists($target) || is_link($target)) {
                throw new RuntimeException('Zielpfad ist kein Verzeichnis: ' . $current);
            }
            if (isset($rollbackIndex['directory:' . $current])) {
                continue;
            }
            $this->ensureDirectory($target, 0755);
            $rollbackPlan[] = [
                'type' => 'directory',
                'path' => $current,
            ];
            $rollbackIndex['directory:' . $current] = count($rollbackPlan) - 1;
            $this->writeJsonAtomically($rollbackPlanPath, $rollbackPlan);
        }
    }

    /**
     * Liest das installierte Manifest nur nach erneuter Authentizitätsprüfung.
     *
     * Ohne lokale Datei wird ein leeres Manifest zurückgegeben. Rohbytes und
     * gespeicherte Signatur müssen mit dem aktuellen öffentlichen Schlüssel
     * verifizierbar sein. Modulname, Dateiliste, Hashformat, erlaubte Pfade und
     * Ausschlüsse werden erneut geprüft. Eine ungültige Datei gilt absichtlich
     * als nicht auswertbarer Stand und darf keine Löschentscheidung treiben.
     *
     * @return array<string,mixed> Validiertes Manifest oder [].
     *
     * @sideeffect Liest installed-manifest.json und prüft die Signatur mit Sodium.
     */
    private function readInstalledManifest(): array
    {
        $path = $this->cacheDir . '/' . self::INSTALLED_MANIFEST_FILE;
        if (!is_file($path)) {
            return [];
        }
        $stored = json_decode((string) file_get_contents($path), true);
        if (
            !is_array($stored)
            || !is_string($stored['raw'] ?? null)
            || !is_string($stored['signature'] ?? null)
            || !$this->verifyManifestSignature($stored['raw'], $stored['signature'])
        ) {
            return [];
        }
        $manifest = json_decode($stored['raw'], true);
        if (
            !is_array($manifest)
            || ($manifest['module'] ?? '') !== $this->moduleName
            || !is_array($manifest['files'] ?? null)
        ) {
            return [];
        }
        foreach ($manifest['files'] as $pathValue => $hash) {
            if (
                !is_string($pathValue)
                || !is_string($hash)
                || preg_match('/^[a-f0-9]{64}$/i', $hash) !== 1
                || !$this->isAllowed($pathValue)
                || $this->isExcluded($pathValue)
            ) {
                return [];
            }
        }
        return $manifest;
    }

    /**
     * Aktualisiert die installierte Modulversion in der modified-Konfiguration.
     *
     * Der Konfigurationsschlüssel wird aus modulePrefix gebildet, durch
     * modifieds Datenbankhelfer maskiert und zuerst per SELECT gesucht. Nur ein
     * vorhandener Eintrag darf aktualisiert werden; ein fehlender Schlüssel wird
     * als Installationsfehler behandelt statt stillschweigend neu angelegt.
     *
     * @param string $version Bereits validierte Zielversion.
     *
     * @throws RuntimeException Wenn Datensatz fehlt oder das Update fehlschlägt.
     * @sideeffect Ändert configuration_value und last_modified in TABLE_CONFIGURATION.
     */
    private function setInstalledVersion(string $version): void
    {
        $key = 'MODULE_' . $this->modulePrefix . '_VERSION';
        $escapedKey = xtc_db_input($key);
        $escapedVersion = xtc_db_input($version);
        $query = xtc_db_query(
            "SELECT configuration_id FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $escapedKey . "' LIMIT 1"
        );
        if ($query && xtc_db_num_rows($query) > 0) {
            $result = xtc_db_query(
                "UPDATE " . TABLE_CONFIGURATION
                . " SET configuration_value = '" . $escapedVersion . "', last_modified = NOW()"
                . " WHERE configuration_key = '" . $escapedKey . "'"
            );
            if ($result === false) {
                throw new RuntimeException('Die installierte Modulversion konnte nicht aktualisiert werden.');
            }
            return;
        }
        throw new RuntimeException('Die installierte Modulversion konnte nicht in der Konfiguration gefunden werden.');
    }

    /**
     * Bildet einen portablen Paketpfad sicher auf den tatsächlichen Shop-Pfad ab.
     *
     * Das logische Präfix admin wird durch das konfigurierte reale Admin-Verzeichnis
     * ersetzt. Vor der Rückgabe wird jeder bereits vorhandene Elternpfad auf
     * symbolische Links geprüft, damit ein Write nicht über einen Symlink außerhalb
     * der Shop-Wurzel geleitet werden kann. Der endgültige Dateiname selbst wird
     * bei Schreibvorgängen zusätzlich geprüft.
     *
     * @param string $relativePath Validierbarer portabler Paket- oder Stage-Pfad.
     *
     * @return string Absoluter Pfad innerhalb der Shop-Wurzel.
     *
     * @throws RuntimeException Bei unsicherem Pfad oder symbolischem Elternverzeichnis.
     */
    private function safeTargetPath(string $relativePath): string
    {
        $this->assertSafeRelativePath($relativePath, 'Zielpfad');
        $mappedPath = $relativePath;
        if ($relativePath === 'admin') {
            $mappedPath = $this->adminDirectory;
        } elseif (strpos($relativePath, 'admin/') === 0) {
            $mappedPath = $this->adminDirectory . '/' . substr($relativePath, strlen('admin/'));
        }
        $target = $this->shopRoot . '/' . $mappedPath;
        $existing = $this->shopRoot;
        $segments = explode('/', $mappedPath);
        array_pop($segments);
        foreach ($segments as $segment) {
            $existing .= '/' . $segment;
            if (is_link($existing)) {
                throw new RuntimeException('Symbolische Verzeichnisse sind als Updateziel nicht erlaubt: ' . $relativePath);
            }
        }
        return $target;
    }

    /**
     * Verwirft gefährliche oder nicht portable relative Pfade.
     *
     * Erlaubt sind ausschließlich nichtleere POSIX-artige relative Pfade mit /.
     * NUL-Bytes, Backslashes, absolute Unix-/Windows-Pfade, doppelte Trenner,
     * Leer- oder Punktsegmente, Doppelpunkte, nachgestellte Leerzeichen/Punkte
     * und unter Windows reservierte Gerätenamen werden abgelehnt.
     *
     * @param string $path Zu prüfender relativer Pfad.
     * @param string $label Kontextbezeichnung für eine verständliche Fehlermeldung.
     *
     * @throws RuntimeException Sobald ein unsicheres Merkmal gefunden wird.
     */
    private function assertSafeRelativePath(string $path, string $label): void
    {
        if (
            $path === ''
            || strpos($path, "\0") !== false
            || strpos($path, '\\') !== false
            || substr($path, 0, 1) === '/'
            || preg_match('/^[A-Za-z]:/', $path)
            || strpos($path, '//') !== false
        ) {
            throw new RuntimeException($label . ' ist nicht sicher: ' . $path);
        }
        $trimmed = rtrim($path, '/');
        foreach (explode('/', $trimmed) as $segment) {
            $windowsReserved = preg_match(
                '/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i',
                $segment
            ) === 1;
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || strpos($segment, ':') !== false
                || $segment !== rtrim($segment, " .")
                || $windowsReserved
            ) {
                throw new RuntimeException($label . ' ist nicht sicher: ' . $path);
            }
        }
    }

    /**
     * Führt eine begrenzte HTTPS-Anfrage an GitHub mit kontrollierten Redirects aus.
     *
     * Automatische cURL-Redirects sind deaktiviert, damit jedes Location-Ziel
     * einzeln validiert werden kann. Antworten werden über einen Callback
     * gesammelt und auf 1 MiB begrenzt. TLS-Zertifikat und Hostname werden geprüft;
     * Authentifizierung wird bei Weiterleitungen nicht an andere Hosts übernommen.
     * Maximal vier Redirect-Schritte werden verarbeitet.
     *
     * @param string $url Bereits erwartete oder aus geprüftem Redirect stammende URL.
     * @param string $accept Wert des Accept-Headers für GitHub-API oder Asset.
     *
     * @return string Unveränderter Antwortkörper eines HTTP-2xx-Ergebnisses.
     *
     * @throws RuntimeException Bei ungültiger URL, cURL-/Netzwerkfehler,
     *         Größenüberschreitung, HTTP-Fehler oder Redirect-Schleife.
     * @sideeffect Führt eine externe HTTPS-Anfrage aus.
     */
    private function request(string $url, string $accept): string
    {
        $attempt = 0;
        $currentUrl = $url;
        while ($attempt++ < 4) {
            $this->assertGithubUrl($currentUrl);
            $handle = curl_init($currentUrl);
            if ($handle === false) {
                throw new RuntimeException('cURL konnte nicht initialisiert werden.');
            }
            $responseBody = '';
            $headers = '';
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_WRITEFUNCTION => function ($curlHandle, string $chunk) use (&$responseBody): int {
                    $length = strlen($chunk);
                    if (strlen($responseBody) + $length > 1024 * 1024) {
                        return 0;
                    }
                    $responseBody .= $chunk;
                    return $length;
                },
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => $this->checkConnectTimeout,
                CURLOPT_TIMEOUT => $this->checkTimeout,
                CURLOPT_HTTPHEADER => $this->githubHeaders($accept, $currentUrl),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_UNRESTRICTED_AUTH => false,
                CURLOPT_HEADER => false,
                CURLOPT_HEADERFUNCTION => static function ($curlHandle, string $header) use (&$headers): int {
                    $headers .= $header;
                    return strlen($header);
                },
            ]);
            $response = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = (string) curl_error($handle);
            curl_close($handle);
            if ($response === false) {
                throw new RuntimeException($error !== '' ? $error : 'GitHub-Antwort konnte nicht gelesen werden.');
            }
            $body = $responseBody;
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if (!preg_match('/^Location:\s*(.+)$/mi', $headers, $match)) {
                    throw new RuntimeException('GitHub-Redirect ohne Ziel.');
                }
                $currentUrl = $this->resolveRedirectUrl($currentUrl, trim($match[1]));
                continue;
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException($error !== '' ? $error : 'GitHub antwortete mit HTTP ' . $status . '.');
            }
            return $body;
        }
        throw new RuntimeException('Zu viele GitHub-Redirects.');
    }

    /**
     * Lädt ein Release-Archiv begrenzt und mit erneut geprüften Redirects herunter.
     *
     * Der Download wird direkt in die angegebene Zieldatei geschrieben. Zwischen
     * vier erlaubten Weiterleitungen wird jedes Ziel validiert. Fortschritts-
     * rückmeldung, CURLOPT_MAXFILESIZE und eine abschließende Dateigröße verhindern
     * die Überschreitung der konfigurierten Archivgrenze. Bei Fehlern wird die
     * teilweise Zieldatei entfernt.
     *
     * @param string $url Validierte GitHub-URL des exakten ZIP-Assets.
     * @param string $destination Schreibziel innerhalb der privaten Update-Stage.
     *
     * @throws RuntimeException Bei Vorbereitung, Netzwerk-, HTTP-, Redirect- oder
     *         Größenfehlern.
     * @sideeffect Überschreibt $destination und kann es bei Fehlern löschen.
     */
    private function downloadFile(string $url, string $destination): void
    {
        $currentUrl = $url;
        $downloadedBytes = 0;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->assertGithubUrl($currentUrl);
            $file = fopen($destination, 'wb');
            $handle = curl_init($currentUrl);
            if ($handle === false || $file === false) {
                if (is_resource($handle)) {
                    curl_close($handle);
                }
                if (is_resource($file)) {
                    fclose($file);
                }
                throw new RuntimeException('Download konnte nicht vorbereitet werden.');
            }
            $headers = '';
            $downloadedBytes = 0;
            $progressCallback = function (
                $curlHandle,
                $downloadSize,
                $downloaded,
                $uploadSize,
                $uploaded
            ) use (&$downloadedBytes): int {
                $downloadedBytes = (int) $downloaded;
                return $downloadedBytes > $this->maximumArchiveSize ? 1 : 0;
            };
            $progressOption = defined('CURLOPT_XFERINFOFUNCTION')
                ? constant('CURLOPT_XFERINFOFUNCTION')
                : constant('CURLOPT_PROGRESSFUNCTION');
            curl_setopt_array($handle, [
                CURLOPT_FILE => $file,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_HTTPHEADER => $this->githubHeaders('application/octet-stream', $currentUrl),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_UNRESTRICTED_AUTH => false,
                CURLOPT_MAXFILESIZE => $this->maximumArchiveSize,
                CURLOPT_NOPROGRESS => false,
                $progressOption           => $progressCallback,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $header) use (&$headers): int {
                    $headers .= $header;
                    return strlen($header);
                },
            ]);
            $success = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $error = (string) curl_error($handle);
            curl_close($handle);
            fclose($file);
            if ($success && in_array($status, [301, 302, 303, 307, 308], true)) {
                if (!preg_match('/^Location:\s*(.+)$/mi', $headers, $match)) {
                    @unlink($destination);
                    throw new RuntimeException('GitHub-Redirect ohne Ziel.');
                }
                $currentUrl = $this->resolveRedirectUrl($currentUrl, trim($match[1]));
                continue;
            }
            if (!$success || $status < 200 || $status >= 300) {
                @unlink($destination);
                throw new RuntimeException(
                    $error !== '' ? $error : 'Release-Download schlug mit HTTP ' . $status . ' fehl.'
                );
            }
            break;
        }
        if ($attempt >= 4) {
            @unlink($destination);
            throw new RuntimeException('Zu viele GitHub-Redirects.');
        }
        $size = filesize($destination);
        if ($downloadedBytes > $this->maximumArchiveSize) {
            @unlink($destination);
            throw new RuntimeException('Das Release-Archiv überschreitet die Größenbegrenzung.');
        }
        if ($size === false || $size <= 0 || $size > $this->maximumArchiveSize) {
            @unlink($destination);
            throw new RuntimeException('Die Größe des Release-Archivs ist ungültig.');
        }
    }

    /**
     * Erzeugt die für GitHub erlaubten HTTP-Kopfzeilen.
     *
     * Accept, User-Agent und die angeheftete GitHub-API-Version werden immer
     * gesetzt. Ein konfigurierter Bearer-Token wird ausschließlich bei einem Host
     * api.github.com hinzugefügt; Asset-Downloads und sonstige Redirect-Hosts
     * erhalten ihn nicht.
     *
     * @param string $accept Erwarteter Medientyp der Antwort.
     * @param string $url Ziel-URL, deren Host für Tokenfreigabe geprüft wird.
     *
     * @return list<string> Vollständige cURL-Headerzeilen.
     */
    private function githubHeaders(string $accept, string $url): array
    {
        $headers = [
            'Accept: ' . $accept,
            'User-Agent: BX-GitHub-Module-Updater/1.0',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        if ($this->githubToken !== null && strtolower((string) parse_url($url, PHP_URL_HOST)) === 'api.github.com') {
            $headers[] = 'Authorization: Bearer ' . $this->githubToken;
        }
        return $headers;
    }

    /**
     * Erzwingt eine zulässige, authentifizierungsfreie HTTPS-GitHub-URL.
     *
     * Erlaubt sind ausschließlich api.github.com, github.com,
     * objects.githubusercontent.com und release-assets.githubusercontent.com
     * auf Standardport 443. Benutzerinformationen in der URL sind verboten.
     *
     * @param string $url Zu prüfende URL.
     *
     * @throws RuntimeException Bei einem unerwarteten Protokoll, Host, Port oder
     *         eingebetteten Zugangsdaten.
     */
    private function assertGithubUrl(string $url): void
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (
            $scheme !== 'https'
            || !in_array($host, [
                'api.github.com',
                'github.com',
                'objects.githubusercontent.com',
                'release-assets.githubusercontent.com',
            ], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)
        ) {
            throw new RuntimeException('Unerwartete Download-URL von GitHub.');
        }
    }

    /**
     * Prüft, ob eine Asset-URL dem konfigurierten Repository und Dateinamen entspricht.
     *
     * API-Assets müssen exakt /releases/assets/<numerische-id> innerhalb des
     * Repositories sein. Browser-Download-URLs müssen den Pfad
     * /owner/repo/releases/download/<tag>/<asset> haben. Damit wird verhindert,
     * dass Release-Metadaten auf ein anderes Repository oder einen anderen
     * Dateinamen umleiten.
     *
     * @param string $url Zu prüfende GitHub-Asset-URL.
     * @param string $expectedAssetName Erwarteter, exakter Dateiname.
     *
     * @return bool True nur für eine syntaktisch und repositoryseitig passende URL.
     */
    private function isExpectedAssetUrl(string $url, string $expectedAssetName): bool
    {
        try {
            $this->assertGithubUrl($url);
        } catch (Throwable $exception) {
            return false;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        $repository = preg_quote(rawurlencode($this->owner) . '/' . rawurlencode($this->repo), '#');
        $asset = preg_quote(rawurlencode($expectedAssetName), '#');
        if ($host === 'api.github.com') {
            return preg_match('#^/repos/' . $repository . '/releases/assets/[0-9]+$#i', $path) === 1;
        }
        return preg_match(
            '#^/' . $repository . '/releases/download/v?[^/]+/' . $asset . '$#i',
            $path
        ) === 1;
    }

    /**
     * Wandelt den Location-Wert eines HTTP-Redirects in eine absolute URL um.
     *
     * Vollständige URLs werden unverändert übernommen und erst anschließend vom
     * Aufrufer mit assertGithubUrl() validiert. Protokollrelative, absolute,
     * query-only und relative Ziele werden nach RFC-artiger Basisauflösung
     * verarbeitet; .- und ..-Segmente werden dabei normalisiert.
     *
     * @param string $baseUrl URL der Anfrage, die den Redirect geliefert hat.
     * @param string $location Rohwert des Location-Headers.
     *
     * @return string Aufgelöstes absolutes Redirect-Ziel.
     *
     * @throws RuntimeException Bei leerem Ziel oder ungültiger Basis-URL.
     */
    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if ($location === '') {
            throw new RuntimeException('GitHub-Redirect ohne Ziel.');
        }
        if (filter_var($location, FILTER_VALIDATE_URL)) {
            return $location;
        }

        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('Die Redirect-Basis-URL ist ungültig.');
        }
        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (isset($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }
        if (substr($location, 0, 2) === '//') {
            return $parts['scheme'] . ':' . $location;
        }
        if (substr($location, 0, 1) === '/') {
            return $origin . $location;
        }
        if (substr($location, 0, 1) === '?') {
            return $origin . ($parts['path'] ?? '/') . $location;
        }

        $basePath = $parts['path'] ?? '/';
        $slashPosition = strrpos($basePath, '/');
        $directory = $slashPosition === false ? '/' : substr($basePath, 0, $slashPosition + 1);
        $combined = $directory . $location;
        $segments = [];
        foreach (explode('/', $combined) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        return $origin . '/' . implode('/', $segments);
    }

    /**
     * Prüft, ob ein portabler Pfad unter einem Ausschlusspräfix liegt.
     *
     * Vergleiche sind absichtlich unabhängig von Groß-/Kleinschreibung, damit
     * unterschiedliche Dateisysteme nicht durch eine nur anders geschriebene
     * Konfiguration umgangen werden. Ein Pfad ist ausgeschlossen, wenn er dem
     * Eintrag gleicht oder ein echtes Unterverzeichnis davon ist.
     *
     * @param string $path Portabler relativer Pfad.
     * @return bool True bei exakt passendem oder nachgeordnetem Ausschlusspfad.
     */
    private function isExcluded(string $path): bool
    {
        $normalizedPath = strtolower($path);
        foreach ($this->excludePaths as $excluded) {
            $normalizedExcluded = strtolower($excluded);
            if (
                $normalizedPath === $normalizedExcluded
                || strpos($normalizedPath, $normalizedExcluded . '/') === 0
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Entscheidet, ob eine konkrete Release-Datei installiert werden darf.
     *
     * Vor der Positivlistenprüfung werden Dotfiles, Cache-Dateien, index.php,
     * Serverkonfigurationen und configure.php blockiert. Danach muss der Pfad exakt
     * einem allowed_paths-Eintrag entsprechen oder unterhalb davon liegen. Auch
     * hier erfolgt der Vergleich unabhängig von Groß-/Kleinschreibung.
     *
     * @param string $path Portabler Datei- oder Manifestpfad.
     * @return bool True nur bei unkritischem, positiv freigegebenem Pfad.
     */
    private function isAllowed(string $path): bool
    {
        $normalizedPath = strtolower($path);
        if (
            substr(basename($path), 0, 1) === '.'
            || strpos($path, '/.') !== false
            || strpos($path, 'cache/') === 0
            || in_array($path, ['.htaccess', '.user.ini', 'index.php'], true)
            || preg_match('#(^|/)includes/configure\.php$#i', $path) === 1
            || preg_match('#(^|/)admin/includes/configure\.php$#i', $path) === 1
        ) {
            return false;
        }

        foreach ($this->allowedPaths as $allowedPath) {
            $normalizedAllowed = strtolower($allowedPath);
            if (
                $normalizedPath === $normalizedAllowed
                || strpos($normalizedPath, $normalizedAllowed . '/') === 0
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Entscheidet, ob ein Verzeichnispfad Teil eines erlaubten Pfades sein darf.
     *
     * Anders als isAllowed() akzeptiert diese Prüfung sowohl Elternverzeichnisse
     * eines allowed_paths-Eintrags als auch Verzeichnisse darunter. Sie wird beim
     * Rollback für neue Verzeichnisse benötigt, deren Name selbst nicht zwingend
     * vollständig in der Positivliste steht.
     *
     * @param string $path Relativer Verzeichnispfad.
     * @return bool True bei überlappendem erlaubtem Präfix.
     */
    private function isAllowedDirectory(string $path): bool
    {
        $normalizedDirectory = rtrim(strtolower($path), '/') . '/';
        foreach ($this->allowedPaths as $allowedPath) {
            $normalizedAllowed = rtrim(strtolower($allowedPath), '/') . '/';
            if (
                strpos($normalizedAllowed, $normalizedDirectory) === 0
                || strpos($normalizedDirectory, $normalizedAllowed) === 0
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalisiert die Eingabedarstellung einer Versionsnummer.
     *
     * Umgebende Leerzeichen und genau das führende Git-Tag-Präfix v oder V werden
     * entfernt. Eine semantische Validierung findet anschließend in
     * isValidVersion() statt.
     *
     * @param string $version Tag- oder Konfigurationswert.
     * @return string Bereinigte Versionsdarstellung.
     */
    private function normalizeVersion(string $version): string
    {
        return ltrim(trim($version), 'vV');
    }

    /**
     * Prüft, ob eine Version dem unterstützten SemVer-Grundmuster entspricht.
     *
     * Unterstützt werden Major.Minor.Patch mit gültigen numerischen Komponenten,
     * optionalem Pre-Release-Teil und optionalen Build-Metadaten. Ein führendes v
     * darf an dieser Stelle nicht mehr vorhanden sein.
     *
     * @param string $version Bereits normalisierte Versionszeichenkette.
     * @return bool True bei gültiger semantischer Version.
     */
    private function isValidVersion(string $version): bool
    {
        return preg_match(
            '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/',
            $version
        ) === 1;
    }

    /**
     * Prüft, ob eine gültige Kandidatenversion neuer als die Ist-Version ist.
     *
     * @param string $candidate Normalisierte, verfügbare Release-Version.
     * @param string $current Normalisierte installierte Version.
     * @return bool True, wenn der Kandidat gültig und strikt größer ist.
     */
    private function isNewer(string $candidate, string $current): bool
    {
        return $this->isValidVersion($candidate) && version_compare($candidate, $current, '>');
    }

    /**
     * Liefert den vollständigen Pfad des Release-Metadaten-Caches.
     *
     * @return string Modulspezifischer Pfad zu release.json.
     */
    private function cacheFilePath(): string
    {
        return $this->cacheDir . '/' . self::CHECK_CACHE_FILE;
    }

    /**
     * Erzeugt einen sicheren, vollständig befüllten Status ohne Updateangebot.
     *
     * Der Status besitzt stets dieselbe Schlüsselstruktur wie ein erfolgreicher
     * Prüfvorgang. Dadurch können Aufrufer ohne Sonderfälle arbeiten. Die
     * installierte Version ist der Standard für latest_version; optional kann
     * ein bereits ermittelter, aber unvollständiger Release-Tag angezeigt werden.
     *
     * @param string|null $error Optionale nutzerbezogene Fehlerbeschreibung.
     * @param string|null $latestVersion Optionaler GitHub-Tag, falls bekannt.
     *
     * @return array{has_update:bool,current_version:string,latest_version:string,zip_url:?string,sha256:?string,html_url:?string,body:string,checked_at:int,error:?string}
     *         Vollständiger Status mit has_update=false.
     */
    private function emptyStatus(?string $error = null, ?string $latestVersion = null): array
    {
        return [
            'has_update' => false,
            'current_version' => $this->currentVersion,
            'latest_version' => $latestVersion ?? $this->currentVersion,
            'zip_url' => null,
            'sha256' => null,
            'html_url' => null,
            'body' => '',
            'checked_at' => time(),
            'error' => $error,
        ];
    }

    /**
     * Schreibt einen normalisierten Release-Status atomar in den Cache.
     *
     * Das Cache-Verzeichnis wird vorab angelegt und gegen direkten Webzugriff
     * geschützt. Fehlerstatus wird mit aktuellem Zeitstempel und String-Inhalt
     * gespeichert, damit dessen kurze Gültigkeit korrekt berechnet werden kann.
     *
     * @param array<string,mixed> $status Status aus loadLatestRelease().
     * @throws RuntimeException Bei Fehlern der Verzeichnis- oder JSON-Schreibvorgänge.
     * @sideeffect Schreibt oder ersetzt release.json.
     */
    private function writeCache(array $status): void
    {
        $this->protectCacheDirectory();
        if ($status['error'] !== null) {
            $status['checked_at'] = time();
            $status['error'] = (string) $status['error'];
        }
        $this->writeJsonAtomically($this->cacheFilePath(), $status);
    }

    /**
     * Serialisiert ein Array und ersetzt eine JSON-Datei möglichst atomar.
     *
     * Der Zielordner wird bei Bedarf erzeugt. Der Inhalt wird zunächst in eine
     * zufällig benannte, exklusiv geschriebene temporäre Datei gelegt. Anschließend
     * ersetzt rename() die Zielversion. Kann die Plattform ein vorhandenes Ziel
     * nicht direkt ersetzen, wird es erst nach erfolgreichem ersten Schreibversuch
     * kontrolliert gelöscht und erneut ersetzt; temporäre Dateien werden bei
     * Fehlern möglichst entfernt.
     *
     * @param string $path Vollständiger Zielpfad.
     * @param array<string,mixed> $value Zu serialisierender Zustandsdatensatz.
     *
     * @throws RuntimeException Bei JSON-, Schreib- oder Ersetzungsfehlern.
     * @sideeffect Erstellt oder ersetzt die angegebene JSON-Datei.
     */
    private function writeJsonAtomically(string $path, array $value): void
    {
        $this->ensureDirectory(dirname($path));
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            throw new RuntimeException('JSON-Daten konnten nicht erzeugt werden.');
        }
        $temporary = $path . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, $json, LOCK_EX) === false) {
            throw new RuntimeException('Datei konnte nicht geschrieben werden: ' . basename($path));
        }
        if (!rename($temporary, $path)) {
            if (is_file($path) && !unlink($path)) {
                @unlink($temporary);
                throw new RuntimeException('Vorhandene JSON-Datei konnte nicht ersetzt werden.');
            }
            if (!rename($temporary, $path)) {
                @unlink($temporary);
                throw new RuntimeException('JSON-Datei konnte nicht installiert werden.');
            }
        }
    }

    /**
     * Stellt sicher, dass ein Verzeichnis einschließlich Eltern existiert.
     *
     * Bereits vorhandene Verzeichnisse werden unverändert übernommen. Eine
     * potenziell parallele Anlage durch einen anderen Prozess gilt als Erfolg,
     * wenn der Zielpfad danach tatsächlich ein Verzeichnis ist.
     *
     * @param string $path Vollständiger oder kontextabhängiger Verzeichnispfad.
     * @param int $mode Berechtigungsmodus für neu angelegte Verzeichnisse.
     *
     * @throws RuntimeException Wenn der Pfad nicht angelegt werden kann.
     * @sideeffect Kann eine Verzeichniskette rekursiv erzeugen.
     */
    private function ensureDirectory(string $path, int $mode = 0755): void
    {
        if (is_dir($path)) {
            return;
        }
        if (!mkdir($path, $mode, true) && !is_dir($path)) {
            throw new RuntimeException('Verzeichnis konnte nicht angelegt werden: ' . basename($path));
        }
    }

    /**
     * Legt das Cache-Verzeichnis an und verhindert direkten Apache-Webzugriff.
     *
     * Falls noch keine .htaccess existiert, wird eine Konfiguration für Apache
     * 2.4 und ältere Versionen geschrieben. Eine vorhandene Datei wird bewusst
     * nicht überschrieben.
     *
     * @throws RuntimeException Bei nicht anlegbarem Verzeichnis oder Schreibfehler.
     * @sideeffect Erzeugt Cache-Verzeichnis und gegebenenfalls .htaccess.
     */
    private function protectCacheDirectory(): void
    {
        $this->ensureDirectory($this->cacheDir);
        $protectionFile = $this->cacheDir . '/.htaccess';
        if (
            !is_file($protectionFile)
            && file_put_contents(
                $protectionFile,
                "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
                LOCK_EX
            ) === false
        ) {
            throw new RuntimeException('Das Cache-Verzeichnis konnte nicht abgesichert werden.');
        }
    }

    /**
     * Liefert ausschließlich eine sichere öffentliche GitHub-Webseiten-URL.
     *
     * Die URL muss syntaktisch gültig sein, HTTPS verwenden und den Host github.com
     * besitzen. API- und Asset-Download-Hosts werden absichtlich nicht als
     * klickbare Release-Webseiten freigegeben.
     *
     * @param mixed $url Wert aus einer externen GitHub-API-Antwort.
     * @return string|null Vertrauenswürdige HTTPS-Web-URL oder null.
     */
    private function safeGithubReleaseUrl(mixed $url): ?string
    {
        if (!is_string($url) || !filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
            && $host === 'github.com'
            ? $url
            : null;
    }

    /**
     * Bereinigt liegengebliebene Update-Stages des vorherigen Prozesslaufs.
     *
     * Temporäre trash-Verzeichnisse werden zuerst rekursiv entfernt. Für jede
     * echte stage-* werden zwei Zustände unterschieden: Bei festgeschriebenem
     * Commit bleibt der installierte Zielzustand erhalten und nur die Stage wird
     * bereinigt. Bei unterbrochenem, nicht festgeschriebenem Vorgang werden
     * Dateien, Verzeichnisse, Manifest und Version über Rollback und Metadaten
     * wiederhergestellt. Fehler verhindern den Start eines weiteren Updates.
     *
     * @throws RuntimeException Wenn ein früherer Vorgang nicht vollständig
     *         wiederhergestellt werden kann.
     * @sideeffect Löscht Stages oder setzt Shop- und Konfigurationszustände zurück.
     */
    private function recoverStaleStages(): void
    {
        foreach ((array) glob($this->cacheDir . '/trash-*') as $trashDir) {
            if (is_dir($trashDir) && !is_link($trashDir)) {
                $this->removeTree($trashDir);
            }
        }
        $entries = glob($this->cacheDir . '/stage-*');
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $stageDir) {
            if (!is_dir($stageDir)) {
                continue;
            }
            if ($this->isCommittedStage($stageDir)) {
                $this->removeStageAfterCommit($stageDir);
                continue;
            }
            $errors = $this->rollback($stageDir);
            $errors = array_merge($errors, $this->restoreStageMetadata($stageDir));
            if ($errors !== []) {
                throw new RuntimeException(
                    'Ein vorheriger Updatevorgang konnte nicht vollständig wiederhergestellt werden. '
                    . 'Stage: ' . basename($stageDir)
                );
            }
            $this->removeTree($stageDir);
        }
    }

    /**
     * Erkennt, ob eine Stage dauerhaft als erfolgreich installiert gilt.
     *
     * Der Commit-Marker allein genügt nicht: Seine version muss als Zeichenkette
     * lesbar sein und exakt mit dem aktuellen VERSION-Konfigurationswert aus der
     * Datenbank übereinstimmen. Dadurch wird ein lediglich vorhandener, aber
     * nicht plausibler Marker nicht als Abschluss behandelt.
     *
     * @param string $stageDir Zu prüfende Stage.
     * @return bool True nur bei plausibler Commit-Markierung und passender DB-Version.
     */
    private function isCommittedStage(string $stageDir): bool
    {
        $markerPath = $stageDir . '/' . self::COMMIT_MARKER_FILE;
        if (!is_file($markerPath)) {
            return false;
        }
        $marker = json_decode((string) file_get_contents($markerPath), true);
        return is_array($marker)
            && is_string($marker['version'] ?? null)
            && (string) $marker['version'] === $this->readInstalledVersion();
    }

    /**
     * Kennzeichnet eine abgeschlossene Stage durch Umbenennen und bereinigt sie.
     *
     * Das Verzeichnis wird aus dem stage-Namensraum in einen trash-Namensraum
     * verschoben. Diese Trennung verhindert, dass eine Recovery es versehentlich
     * zurückrollt. Danach wird der gesamte nicht mehr benötigte Inhalt gelöscht.
     *
     * @param string $stageDir Erfolgreich abgeschlossene Stage.
     *
     * @throws RuntimeException Wenn die Stage nicht in den Cleanup-Bereich
     *         verschoben werden kann.
     * @sideeffect Benennt Stage um und löscht Sicherungs-/Downloadartefakte.
     */
    private function markStageCommitted(string $stageDir): void
    {
        $trashDir = dirname($stageDir) . '/trash-' . substr(basename($stageDir), strlen('stage-'));
        if (!rename($stageDir, $trashDir)) {
            throw new RuntimeException('Committed Stage konnte nicht in den Cleanup-Bereich verschoben werden.');
        }
        $this->removeTree($trashDir);
    }

    /**
     * Bereinigt die Artefakte einer bereits festgeschriebenen Stage.
     *
     * Eine noch unter stage-* liegende Stage wird nach Möglichkeit nach trash-*
     * verschoben. Kann das Verschieben nicht erfolgen, bleibt sie für einen
     * späteren Versuch bestehen. Dateien des installierten Moduls werden nie
     * zurückgerollt.
     *
     * @param string $stageDir Bereits als committed erkannte Stage.
     * @sideeffect Löscht Stage-/Trash-Verzeichnis, sofern möglich.
     */
    private function removeStageAfterCommit(string $stageDir): void
    {
        $trashDir = dirname($stageDir) . '/trash-' . substr(basename($stageDir), strlen('stage-'));
        if (is_dir($stageDir) && !rename($stageDir, $trashDir)) {
            return;
        }
        $this->removeTree($trashDir);
    }

    /**
     * Liest die aktuell in modified gespeicherte Modulversion.
     *
     * Der Schlüssel wird aus modulePrefix abgeleitet. Fehlende Datenbankantwort
     * oder kein Datensatz werden absichtlich als leere Zeichenkette dargestellt,
     * damit ein Commit-Marker in diesem Fall nicht fälschlich als gültig gilt.
     *
     * @return string Gespeicherte Version oder '' wenn nicht ermittelbar.
     * @sideeffect Liest TABLE_CONFIGURATION.
     */
    private function readInstalledVersion(): string
    {
        $key = xtc_db_input('MODULE_' . $this->modulePrefix . '_VERSION');
        $query = xtc_db_query(
            "SELECT configuration_value FROM " . TABLE_CONFIGURATION
            . " WHERE configuration_key = '" . $key . "' LIMIT 1"
        );
        if (!$query || xtc_db_num_rows($query) < 1) {
            return '';
        }
        $row = xtc_db_fetch_array($query);
        return (string) ($row['configuration_value'] ?? '');
    }

    /**
     * Liest die Zielversion aus den Stage-Metadaten.
     *
     * Diese Information wird für Fehlermeldung und Audit-Eintrag auch dann
     * benötigt, wenn die aktuelle Installation nicht mehr über den normalen
     * Rückgabeweg abgewickelt wird. Fehlen oder beschädigte Metadaten fallen auf
     * die zuletzt bekannte Ist-Version zurück.
     *
     * @param string $stageDir Aktuelle oder verwaiste Stage.
     * @return string Zielversion oder aktuelle Version als Fallback.
     */
    private function getLatestVersionFromMeta(string $stageDir): string
    {
        $path = $stageDir . '/' . self::STAGE_META_FILE;
        $meta = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        return is_array($meta) ? (string) ($meta['version'] ?? '') : $this->currentVersion;
    }

    /**
     * Stellt Manifest- und Versionszustand einer nicht abgeschlossenen Stage her.
     *
     * Das Feld had_manifest muss den Zustand vor der Installation eindeutig
     * dokumentieren. Gab es ein Manifest, wird die verifizierbare Sicherung
     * wiederhergestellt; gab es keines und wurde inzwischen eines erzeugt, wird
     * es entfernt. Die Datenbankversion wird nur dann auf from_version gesetzt,
     * wenn sie aktuell exakt der im Stage-Datensatz genannten Zielversion
     * entspricht. Einzelne Fehler werden gesammelt, damit beide Bereiche
     * möglichst unabhängig repariert werden.
     *
     * @param string $stageDir Stage mit stage-meta.json und optionalem altem Manifest.
     *
     * @return list<string> Wiederherstellungsfehler für Manifest und/oder Version.
     *
     * @sideeffect Kann installed-manifest.json und TABLE_CONFIGURATION verändern.
     */
    private function restoreStageMetadata(string $stageDir): array
    {
        $metaPath = $stageDir . '/' . self::STAGE_META_FILE;
        if (!is_file($metaPath)) {
            return [];
        }
        $meta = json_decode((string) file_get_contents($metaPath), true);
        if (!is_array($meta)) {
            return ['Stage-Metadaten konnten nicht gelesen werden.'];
        }
        $errors = [];
        $installedPath = $this->cacheDir . '/' . self::INSTALLED_MANIFEST_FILE;
        $previousPath = $stageDir . '/previous-installed-manifest.json';
        try {
            if (!array_key_exists('had_manifest', $meta)) {
                throw new RuntimeException(
                    'Der Manifest-Ausgangszustand ist unbekannt; vorhandenes Manifest bleibt unverändert.'
                );
            }
            if ((bool) $meta['had_manifest']) {
                if (!is_file($previousPath)) {
                    throw new RuntimeException('Sicherung des installierten Manifests fehlt.');
                }
                $previous = json_decode((string) file_get_contents($previousPath), true);
                if (!is_array($previous)) {
                    throw new RuntimeException('Sicherung des installierten Manifests ist ungültig.');
                }
                $this->writeJsonAtomically($installedPath, $previous);
            } elseif (is_file($installedPath)) {
                if (!unlink($installedPath)) {
                    throw new RuntimeException('Neu angelegtes Manifest konnte nicht entfernt werden.');
                }
            }
        } catch (Throwable $exception) {
            $errors[] = 'Manifest: ' . $exception->getMessage();
        }
        try {
            $fromVersion = (string) ($meta['from_version'] ?? '');
            $toVersion = (string) ($meta['version'] ?? '');
            if (
                $fromVersion !== ''
                && $toVersion !== ''
                && $this->readInstalledVersion() === $toVersion
            ) {
                $this->setInstalledVersion($fromVersion);
            }
        } catch (Throwable $exception) {
            $errors[] = 'Version: ' . $exception->getMessage();
        }
        return $errors;
    }

    /**
     * Hängt einen kompakten JSON-Lines-Datensatz an das Update-Audit-Log an.
     *
     * Erfolg oder Fehler, Version, ZIP-Prüfsumme, Zahl geänderter Dateien, Fehlertext
     * und atomarer Zeitstempel werden protokolliert. Audit-Ausgabe darf ein bereits
     * abgeschlossenes Update niemals nachträglich fehlschlagen lassen; deshalb
     * werden alle lokalen Schreib- und Kodierungsfehler bewusst unterdrückt.
     *
     * @param bool $success Ob der dokumentierte Updatevorgang erfolgreich war.
     * @param string $version Betroffene Zielversion.
     * @param string $zipHash SHA-256 des vollständigen ZIP, sofern bekannt.
     * @param int $changedFiles Anzahl geänderter Dateien.
     * @param string $error Optionale Fehler- oder Hinweisbeschreibung.
     *
     * @sideeffect Hängt einen Datensatz an update-audit.log an; Fehler bleiben
     *             absichtlich ohne Rückwirkung.
     */
    private function writeAuditEntry(
        bool $success,
        string $version,
        string $zipHash,
        int $changedFiles,
        string $error = ''
    ): void {
        try {
            $entry = [
                'timestamp' => date(DATE_ATOM),
                'success' => $success,
                'version' => $version,
                'zip_sha256' => $zipHash,
                'changed_files' => $changedFiles,
                'error' => $error,
            ];
            $json = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($json)) {
                file_put_contents(
                    $this->cacheDir . '/' . self::AUDIT_LOG_FILE,
                    $json . PHP_EOL,
                    FILE_APPEND | LOCK_EX
                );
            }
        } catch (Throwable $exception) {
            // Audit data must not turn a completed update into a failed one.
        }
    }

    /**
     * Entfernt eine Datei, einen Link oder einen gesamten Verzeichnisbaum.
     *
     * Die Methode ist auf interne Stage-/Trash-Pfade zugeschnitten und verwendet
     * absichtlich best-effort-Operationen: Bereinigungsfehler dürfen keinen
     * erfolgreich abgeschlossenen Updatezustand in ein fachliches Fehlschlagen
     * verwandeln. Verzeichnislinks werden selbst gelöscht, niemals verfolgt.
     *
     * @param string $path Vollständiger interner Löschpfad.
     *
     * @sideeffect Löscht vorhandene Dateien, Links und Verzeichnisse soweit möglich.
     */
    private function removeTree(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!is_dir($path) || is_link($path)) {
            @unlink($path);
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink()
                ? @rmdir($entry->getPathname())
                : @unlink($entry->getPathname());
        }
        @rmdir($path);
    }

    /**
     * Entfernt eine einzelne Datei oder einen symbolischen Link bestmöglich.
     *
     * Verzeichnisse werden ausdrücklich nicht entfernt. Die Methode wird etwa
     * zur Invalidierung des Release-Caches nach erfolgreicher Installation
     * verwendet. Ein nicht vorhandener Pfad ist bereits der gewünschte Zustand.
     *
     * @param string $path Vollständiger Dateipfad.
     * @sideeffect Löscht vorhandene Datei oder Link; Fehler werden nicht geworfen.
     */
    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);
        }
    }
}
