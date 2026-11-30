<?php

declare(strict_types=1);

/**
 * BX Module Updater - Systemmodul für modified eCommerce.
 *
 * AUFGABE UND ABGRENZUNG
 * ======================
 * Diese Datei bindet die GitHub-basierte Update-Komponente als reguläres
 * Systemmodul in die Administrationsoberfläche von modified eCommerce ein.
 * Sie enthält bewusst keine Implementierung des eigentlichen Download- oder
 * Signaturprüfmechanismus. Diese Verantwortung liegt vollständig in
 * {@see BxGithubModuleUpdater}; die Klasse in dieser Datei orchestriert dessen
 * Verwendung, erzeugt die Admin-Oberfläche und verarbeitet Benutzeraktionen.
 *
 * FUNKTIONSUMFANG
 * ===============
 * Das Modul stellt unter anderem folgende Funktionen bereit:
 *
 * - Selbstupdate des Updater-Kerns
 * - Übersicht installierter und automatisch erkannter bx_* Systemmodule
 * - Update-Status-Anzeige pro Modul
 * - Cache-Verwaltung und Force-Check
 * - Audit-Log-Einsicht
 * - Diagnose der PHP-Erweiterungen und relevanten Pfade
 * - Erzeugung von Ed25519-Schlüsselpaaren für Release-Signaturen
 *
 * LEBENSZYKLUS IN MODIFIED
 * ========================
 * modified instanziiert diese Klasse beim Aufruf der Systemmodul-Verwaltung.
 * Der Konstruktor lädt die Updater-Klasse, initialisiert die Metadaten des
 * Systemmoduls und erzeugt den Selbstupdate-Status. Die Methoden install(),
 * remove() und keys() sind die Datenbank- bzw. Deinstallationsschnittstellen von
 * modified. display() erzeugt den HTML-Inhalt; process() verarbeitet Aktionen
 * aus dem regulären Hauptformular, während custom() den eigenen Update- und
 * Deinstallationspfad bedient.
 *
 * MODULE REGISTRIEREN
 * ====================
 * Bekannte Module werden nicht hart in dieser Klasse gepflegt. getKnownModules()
 * lädt die Registry unter includes/extra/bx_config/bx_module_registry.php sowie
 * die dort referenzierten Konfigurationsdateien. Jeder Eintrag muss mindestens
 * folgende Informationen liefern: prefix, owner, repo und key. allowed_paths
 * ist optional, wird beim Prüfen eines Moduls aber unverändert an
 * BxGithubModuleUpdater weitergereicht. Ein Modul gilt nur dann als installiert,
 * wenn sowohl die zugehörige STATUS- als auch die VERSION-Konstante definiert
 * ist.
 *
 * SICHERHEITSHINWEISE
 * ===================
 * Die Klasse setzt voraus, dass der Aufrufer bereits über modified authentifiziert
 * und autorisiert wurde und dass schreibende Formulare durch das umgebende
 * modified-Framework geschützt werden. Bei der endgültigen Löschung prüft
 * secureDelete() deshalb zusätzlich Pfadrealität, Admin-Wurzel, Schreibrechte
 * und symbolische Links. Die bei generateSecurityKeys() angezeigte private
 * Schlüsselhälfte darf niemals im Shop, im Quellcode oder in einem Release
 * gespeichert werden; sie gehört ausschließlich in GitHub Secrets bzw. eine
 * sichere Offline-Verwahrung.
 *
 * AUSGABE UND SEITENEFFEKTE
 * =========================
 * Die meisten privaten render*-, create*()- und checkModuleUpdate()-Methoden
 * liefern HTML-Fragmente zurück. Sie verändern in der Regel keinen Zustand.
 * process(), custom(), install() und remove() können dagegen Datenbank,
 * Dateisystem, Cache oder Konfiguration verändern. Netzwerkzugriffe werden über
 * BxGithubModuleUpdater ausgeführt und können abhängig von Cache und Aktion
 * auftreten.
 *
 * @internal Die öffentliche API der Klasse ist die von modified erwartete
 *           Systemmodul-Schnittstelle; private Methoden sind Implementierungsdetails.
 *
 * @package    BX\ModuleUpdater
 * @version    1.3.7
 * @author     Axel Benkert <mail@bx-coding.de>
 * @copyright  2026-present BX Coding
 * @license    GNU General Public License, version 2 or later
 * @link       https://github.com/bx-codemaster/bx-module-updater
 * @since      1.1.0
 * @requires   PHP >= 8.0
 * @requires   ext-sodium
 * @requires   ext-curl
 * @requires   ext-zip
 *
 * @see BxGithubModuleUpdater Die verantwortliche Klasse für Prüfung, Download,
 *      Signaturverifikation, Installation und Rollback.
 */

defined('_VALID_XTC') or die('Direct Access to this location is not allowed.');

/**
 * Systemmodul-Controller für die zentrale BX-Module-Updateverwaltung.
 *
 * Die Instanz hält ausschließlich den Zustand des aktuellen Admin-Requests:
 * den lazy erzeugten Updater für dieses Modul, den beim Konstruktor ermittelten
 * Selbstupdate-Status und die von modified erwarteten Modulmetadaten.
 * Persistenter Zustand liegt in der modified-Konfiguration, in
 * cache/bx_github_updater/ sowie im Audit-Log.
 *
 * Die Kleinbuchstaben im Klassennamen sind Teil des von modified ermittelten
 * Modulnamens und dürfen nicht aus Gründen üblicher PHP-Namenskonventionen
 * geändert werden.
 */
class bx_module_updater {
    /** @var string Eindeutiger, von modified verwendeter Modulcode. */
    public string $code;

    /** @var string Lokalisierter Titel in der Systemmodul-Übersicht. */
    public string $title;

    /** @var string Lokalisierte Beschreibung in der Systemmodul-Übersicht. */
    public string $description;

    /** @var int Sortierposition dieses Systemmoduls. */
    public int $sort_order;

    /** @var bool Aktivierungsstatus aus MODULE_BX_MODULE_UPDATER_STATUS. */
    public bool $enabled;

    /** @var string Version der eingebundenen Updater-Implementierung. */
    public string $version;

    /** @var bool Memoisierter Rückgabewert von check(). */
    private bool $_check;

    /**
     * @var array<string, string> Zusätzliche von modified gerenderte Eigenschaften,
     *      insbesondere die Update-/Refresh-Schaltflächen.
     */
    public array $properties = [];

    /** @var BxGithubModuleUpdater|null Lazy erzeugte Instanz für das Selbstupdate. */
    private ?BxGithubModuleUpdater $githubUpdater = null;

    /**
     * @var array<string, mixed>|null Ergebnis des Selbstupdate-Checks oder null,
     *      wenn der Versionskonfigurationsschlüssel noch nicht existiert.
     */
    private ?array $updateStatus = null;

    /** @var string modified-Statusmarker des Entwicklungsstandes. */
    public string $development_status = 'p';

    /**
     * Initialisiert die modified-Systemmodul-Metadaten und den Selbstupdate-Zustand.
     *
     * Die Updater-Klasse wird über DIR_FS_ADMIN eingebunden, bevor deren Version
     * ausgelesen wird. Danach werden Titel, Beschreibung, Aktivierung und
     * Sortierung aus den von modified bereitgestellten Konstanten übernommen.
     *
     * Existiert bereits MODULE_BX_MODULE_UPDATER_VERSION, gilt das Modul als
     * installiert. In diesem Fall wird synchron ein Update-Check ausgeführt.
     * Der Parameter GET bx_updater_refresh=1 erzwingt dabei eine Neuabfrage;
     * andernfalls darf BxGithubModuleUpdater die zwischengespeicherten
     * Release-Daten verwenden. Ein Installationsbutton wird nur erzeugt, wenn
     * der Check eine neuere Version einschließlich ZIP-URL und SHA-256-Wert
     * geliefert hat.
     *
     * @sideeffect Lädt BxGithubModuleUpdater.php; kann einen GitHub-API-Aufruf
     *             und Cachezugriffe durch checkForUpdate() auslösen.
     */
    public function __construct() {
        require_once DIR_FS_ADMIN . 'includes/classes/BX/Github/BxGithubModuleUpdater.php';

        $migrationFile = DIR_FS_ADMIN
            . 'includes/classes/BX/Github/BxModuleUpdaterMigrations.php';
        if (is_file($migrationFile)) {
            require_once $migrationFile;
        }

        $this->code        = 'bx_module_updater';
        $this->title       = MODULE_BX_MODULE_UPDATER_TITLE;
        $this->description = MODULE_BX_MODULE_UPDATER_DESC;
        $this->sort_order  = defined('MODULE_BX_MODULE_UPDATER_SORT_ORDER') ? (int) MODULE_BX_MODULE_UPDATER_SORT_ORDER : 0;
        $this->enabled     = defined('MODULE_BX_MODULE_UPDATER_STATUS') && MODULE_BX_MODULE_UPDATER_STATUS === 'true';
        $this->version     = BxGithubModuleUpdater::VERSION;
        $this->development_status = 'p';

        if (
            defined('MODULE_BX_MODULE_UPDATER_VERSION')
            && class_exists(BxModuleUpdaterMigrations::class)
        ) {
            try {
                BxModuleUpdaterMigrations::migratePending();
            } catch (Throwable $migrationException) {
                global $messageStack;
                if (isset($messageStack) && is_object($messageStack)) {
                    $messageStack->add_session(
                        'BX Module Updater Datenbankmigration fehlgeschlagen: '
                            . htmlspecialchars($migrationException->getMessage(), ENT_QUOTES, 'UTF-8'),
                        'error'
                    );
                }
            }
        } elseif (defined('MODULE_BX_MODULE_UPDATER_VERSION')) {
            global $messageStack;
            if (isset($messageStack) && is_object($messageStack)) {
                $messageStack->add_session(
                    'BX Module Updater Migrationsklasse fehlt. Keine Datenbankmigration wurde ausgeführt.',
                    'error'
                );
            }
        }

        // Selbstupdate-Check
        if (defined('MODULE_BX_MODULE_UPDATER_VERSION')) {
            $this->updateStatus = $this->getGithubUpdater()->checkForUpdate(
                ($_GET['bx_updater_refresh'] ?? '') === '1'
            );
            $this->properties['button_update'] = $this->createRefreshButton();
            if (
                $this->updateStatus['has_update']
                && !empty($this->updateStatus['zip_url'])
                && !empty($this->updateStatus['sha256'])
            ) {
                $this->properties['button_update'] = $this->createUpdateButton(
                    $this->updateStatus['latest_version'],
                    true
                ) . $this->properties['button_update'];
            }
        }
    }

    /**
     * Verarbeitet Aktionen des regulären Systemmodul-Formulars.
     *
     * Unterstützt werden drei exklusive POST-Aktionen:
     *
     * 1. bx_updater_action=install installiert das zuletzt geprüfte Selbstupdate.
     * 2. bx_updater_clear_cache=1 löscht bekannte Updater-Cachedateien.
     * 3. bx_updater_force_check=1 prüft alle konfigurierten Module ohne
     *    vorhandenen Release-Cache zu verwenden.
     *
     * Jede erkannte Aktion endet nach einer Sitzungsmeldung mit einer
     * Weiterleitung zurück zur Bearbeitungsseite. Ohne passende POST-Daten wird
     * kein Zustand verändert. Die Update-Installation selbst wird bei
     * installLatestUpdate() vollständig validiert und kann als Ergebnis auch
     * mit ok=false enden.
     *
     * @return void
     *
     * @sideeffect Netzwerk-/Dateisystemzugriffe, Cache-Löschung und Redirects.
     */
    public function process(): void {
        // Selbstupdate ausführen
        if (($_POST['bx_updater_action'] ?? '') === 'install') {
            global $messageStack;
            $result = $this->getGithubUpdater()->installLatestUpdate();
            $messageStack->add_session($result['message'], $result['ok'] ? 'success' : 'error');
            xtc_redirect(xtc_href_link(
                FILENAME_MODULE_EXPORT,
                'set=system&module=' . $this->code . '&action=edit'
            ));
        }

        // Cache leeren
        if (($_POST['bx_updater_clear_cache'] ?? '') === '1') {
            global $messageStack;
            $this->clearAllCaches();
            $messageStack->add_session('Alle Updater-Caches wurden geleert.', 'success');
            xtc_redirect(xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit'));
        }

        // Force-Check für alle Module
        if (($_POST['bx_updater_force_check'] ?? '') === '1') {
            global $messageStack;
            $this->forceCheckAllModules();
            $messageStack->add_session('Force-Check für alle Module angestoßen.', 'success');
            xtc_redirect(xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit'));
        }
    }

    /**
     * Rendert den vollständigen Bearbeitungsbereich des Systemmoduls.
     *
     * Die Rückgabe entspricht der von modified erwarteten Form mit einem
     * HTML-Fragment im Schlüssel "text". Sie kombiniert die Standardschaltflächen
     * zum Speichern und Abbrechen, den Hinweis zum Selbstupdate, die Liste der
     * erkannten Module sowie Werkzeuge für Cache, Prüfung und Diagnose.
     *
     * @return array{text: string} HTML-Ausgabe für das modified-Framework.
     *
     * @sideeffect Kann beim Aufbau der Modulübersicht gecachte oder externe
     *             Update-Informationen anfordern.
     */
    public function display(): array {
        $html = '';
        $html .= '<div>' . xtc_button(BUTTON_SAVE) .xtc_button_link(BUTTON_CANCEL, xtc_href_link(FILENAME_MODULE_EXPORT, 'set=' . $_GET['set'] . '&module=bx_module_updater')) . "</div><br />";
        $html .= $this->createSelfUpdateNotice();
        $html .= $this->createModuleOverview();
        $html .= $this->createToolsSection();
        return array('text' => $html);
    }

    /**
     * Prüft, ob das Systemmodul in der Konfiguration installiert ist.
     *
     * Als Installationskennzeichen dient ausschließlich die Existenz des
     * Konfigurationsschlüssels MODULE_BX_MODULE_UPDATER_STATUS. Der Statuswert
     * selbst ist hier unerheblich; ein deaktiviertes, aber installiertes Modul
     * gilt weiterhin als installiert. Das Ergebnis wird innerhalb der Instanz
     * memoisiert, weil modified die Methode mehrfach aufrufen kann.
     *
     * @return bool True, sobald der Status-Konfigurationsschlüssel existiert.
     */
    public function check(): bool {
        if (!isset($this->_check)) {
            $check_query = xtc_db_query("SELECT configuration_value
                                         FROM " . TABLE_CONFIGURATION . "
                                         WHERE configuration_key = 'MODULE_BX_MODULE_UPDATER_STATUS'");
            $this->_check = xtc_db_num_rows($check_query) > 0;
        }
        return $this->_check;
    }

    /**
     * Installiert die Datenbankkonfiguration und die Admin-Zugriffsberechtigung.
     *
     * Der Ablauf ergänzt die Tabelle TABLE_ADMIN_ACCESS um die Modulspalte und
     * aktiviert den Zugriff für alle vorhandenen Datensätze. Anschließend werden
     * freie Gruppen-ID und Sortierposition gesucht, damit keine vorhandene
     * Konfiguration überschrieben wird. Danach werden Konfigurationsgruppe,
     * Standardoptionen und schließlich die separate Schema-Version 1.2.0
     * angelegt.
     *
     * Die gespeicherten Schlüssel werden exakt von keys() beschrieben und
     * müssen bei späteren Schemaänderungen gemeinsam mit der Deinstallation
     * gepflegt werden.
     *
     * @return void
     *
     * @sideeffect Ändert TABLE_ADMIN_ACCESS, TABLE_CONFIGURATION_GROUP und
     *             TABLE_CONFIGURATION.
     */
    public function install(): void {
        $freeIdQuery = xtc_db_query(
            "SELECT COALESCE(MAX(configuration_group_id), 0) + 1 AS id
             FROM " . TABLE_CONFIGURATION_GROUP
        );
        $freeId = $freeIdQuery ? xtc_db_fetch_array($freeIdQuery) : [];
        $groupId = (int) ($freeId['id'] ?? 0);
        if ($groupId <= 0) {
            throw new RuntimeException('Eine freie Konfigurationsgruppen-ID konnte nicht ermittelt werden.');
        }

        $freeSortQuery = xtc_db_query(
            "SELECT COALESCE(MAX(sort_order), 0) + 1 AS sort_order
             FROM " . TABLE_CONFIGURATION_GROUP
        );
        $freeSort = $freeSortQuery ? xtc_db_fetch_array($freeSortQuery) : [];
        $sortOrder = (int) ($freeSort['sort_order'] ?? 0);
        if ($sortOrder <= 0) {
            throw new RuntimeException('Eine freie Sortierreihenfolge für die Konfigurationsgruppe konnte nicht ermittelt werden.');
        }

        $alterResult = xtc_db_query(
            "ALTER TABLE " . TABLE_ADMIN_ACCESS . " ADD bx_module_updater INTEGER(1)"
        );
        if ($alterResult === false) {
            throw new RuntimeException('Die Admin-Access-Spalte des Moduls konnte nicht angelegt werden.');
        }

        $accessResult = xtc_db_query("UPDATE " . TABLE_ADMIN_ACCESS . " SET bx_module_updater = 1");
        if ($accessResult === false) {
            throw new RuntimeException('Die Admin-Berechtigung des Moduls konnte nicht initialisiert werden.');
        }

        $groupResult = xtc_db_query("INSERT INTO " . TABLE_CONFIGURATION_GROUP . "
                      (configuration_group_id, configuration_group_title, configuration_group_description, sort_order, visible)
                      VALUES ($groupId, 'BX Module Updater', 'Zentrale Update-Verwaltung für bx-codemaster Module', $sortOrder, 1)");
        if ($groupResult === false) {
            throw new RuntimeException('Die Konfigurationsgruppe des Moduls konnte nicht angelegt werden.');
        }

        $configs = [
            ['MODULE_BX_MODULE_UPDATER_STATUS', 'true', 1, 'xtc_cfg_select_option(array(\'true\', \'false\'), '],
            ['MODULE_BX_MODULE_UPDATER_SORT_ORDER', '100', 2, 'xtc_convert_value('],
            ['MODULE_BX_MODULE_UPDATER_VERSION', $this->version, 3, 'xtc_convert_value('],
            ['MODULE_BX_MODULE_UPDATER_CONFIG_GROUP_ID', $groupId, 4, 'xtc_convert_value('],
        ];

        foreach ($configs as $i => $c) {
            $configResult = xtc_db_query("INSERT INTO " . TABLE_CONFIGURATION . "
                          (configuration_key, configuration_value, configuration_group_id, sort_order, date_added, set_function)
                          VALUES ('" . xtc_db_input($c[0]) . "', '" . xtc_db_input($c[1]) . "', $groupId, " . (int) $c[2] . ", NOW(), '" . xtc_db_input($c[3]) . "')");
            if ($configResult === false) {
                throw new RuntimeException('Der Konfigurationseintrag ' . $c[0] . ' konnte nicht angelegt werden.');
            }
        }

        // Schema-Version setzen
        $schemaSortQuery = xtc_db_query(
            "SELECT COALESCE(MAX(sort_order), 0) AS max_sort_order
             FROM " . TABLE_CONFIGURATION . "
             WHERE configuration_group_id = " . $groupId
        );
        if (!$schemaSortQuery) {
            throw new RuntimeException('Die Sortierreihenfolge für die Schemaversion konnte nicht ermittelt werden.');
        }
        $schemaSort = xtc_db_fetch_array($schemaSortQuery);
        $schemaSortOrder = ((int) ($schemaSort['max_sort_order'] ?? 0)) + 1;

        $schemaResult = xtc_db_query("INSERT INTO " . TABLE_CONFIGURATION . "
                      (configuration_key, configuration_value, configuration_group_id, sort_order, set_function, date_added)
                      VALUES (
                        'MODULE_BX_MODULE_UPDATER_SCHEMA_VERSION',
                        '1.2.0',
                        " . $groupId . ",
                        " . $schemaSortOrder . ",
                        'xtc_convert_value(',
                        NOW()
                      )");
        if ($schemaResult === false) {
            throw new RuntimeException('Der Konfigurationseintrag für die Schemaversion konnte nicht angelegt werden.');
        }
    }

    /**
     * Entfernt die persistenten Datenbankeinträge des Systemmoduls.
     *
     * Alle durch keys() beschriebenen Konfigurationswerte, die nach ihrem Titel
     * identifizierte Konfigurationsgruppe und die Spalte in TABLE_ADMIN_ACCESS
     * werden gelöscht. Physische Quelldateien werden hier absichtlich nicht
     * entfernt; dafür ist nach modified-Konvention custom() zuständig.
     *
     * @return void
     *
     * @sideeffect Entfernt Konfiguration, Konfigurationsgruppe und ACL-Spalte.
     */
     public function remove(): void {
        $keys = array_map(
            static fn (string $key): string => "'" . xtc_db_input($key) . "'",
            $this->keys()
        );

        xtc_db_query("DELETE FROM " . TABLE_CONFIGURATION ." WHERE configuration_key IN (" . implode(", ", $keys) . ")");
        xtc_db_query("DELETE FROM " . TABLE_CONFIGURATION_GROUP . " WHERE configuration_group_title = 'BX Module Updater'");
        xtc_db_query("ALTER TABLE " . TABLE_ADMIN_ACCESS . " DROP bx_module_updater");
     }

    /**
     * Liefert alle Konfigurationsschlüssel dieses Systemmoduls.
     *
     * modified nutzt diese Liste insbesondere bei der Modulkonfiguration; die
     * Deinstallation verwendet sie ebenfalls, um die zugehörigen Datensätze
     * gezielt zu entfernen. Ein neuer persistenter Schlüssel muss daher hier und
     * in install() aufgenommen werden.
     *
     * @return list<string> Vollständige Liste der eigenen configuration_key-Werte.
     */
    public function keys(): array {
        return [
            'MODULE_BX_MODULE_UPDATER_STATUS',
            'MODULE_BX_MODULE_UPDATER_VERSION',
            'MODULE_BX_MODULE_UPDATER_SORT_ORDER',
            'MODULE_BX_MODULE_UPDATER_CONFIG_GROUP_ID',
            'MODULE_BX_MODULE_UPDATER_SCHEMA_VERSION',
        ];
    }

    /**
     * Verarbeitet den benutzerdefinierten Action-Endpunkt des Systemmoduls.
     *
     * Beim Update (POST bx_updater_action=install) wird dasselbe Selbstupdate
     * wie in process() ausgeführt und eine Sitzungsmeldung gesetzt. Der direkte
     * Aufruf eines "delete=true"-Requests löst anschließend die physische
     * Deinstallation aus. Dabei wird zunächst eine Liste von Dateien und
     * Verzeichnissen sicher gelöscht; erst danach wird die aktuell ausgeführte
     * Systemmoduldatei selbst entfernt und auf die Systemmodul-Übersicht
     * umgeleitet.
     *
     * Fehlschlagende Teillöschungen werden gemeldet und führen zu einer
     * Fehlermeldung. In diesem Fall bleibt die Systemmoduldatei erhalten, damit
     * die Deinstallation erneut versucht werden kann. Die Datenbankdeinstallation
     * erfolgt über den separaten modified-Aufruf von remove().
     *
     * @return void
     *
     * @sideeffect Kann Updates installieren, Moduldateien löschen und den
     *             Request weiterleiten.
     */
    public function custom(): void {
        if (($_POST['bx_updater_action'] ?? '') === 'install') {
            global $messageStack;
            $result = $this->getGithubUpdater()->installLatestUpdate();
            $messageStack->add_session($result['message'], $result['ok'] ? 'success' : 'error');
            return;
        }

        if (($_GET['delete'] ?? '') !== 'true') {
            return;
        }

        global $messageStack;
        $result = true;
        $dirs_and_files = [
            DIR_FS_ADMIN . 'images/icons/heading/bx_module_updater.png',
            DIR_FS_ADMIN . 'includes/classes/BX/Github/BxGithubModuleUpdater.php',
            DIR_FS_ADMIN . 'includes/classes/BX/Github/BxModuleMigration.php',
            DIR_FS_ADMIN . 'includes/classes/BX/Github/BxModuleUpdaterMigrations.php',
            DIR_FS_ADMIN . 'includes/extra/bx_config/bx_modules/bx_module_updater.php',
            DIR_FS_CATALOG . 'cache/bx_github_updater/bx-module-updater',
            DIR_FS_CATALOG . 'lang/english/modules/system/bx_module_updater.php',
            DIR_FS_CATALOG . 'lang/german/modules/system/bx_module_updater.php',
        ];

        foreach ($dirs_and_files as $dir_or_file) {
            if (!$this->secureDelete($dir_or_file)) {
                $messageStack->add_session($dir_or_file . ' konnte nicht gelöscht werden.', 'error');
                $result = false;
            }
        }

        if ($result === false) {
            $messageStack->add_session(
                'Entfernung unvollständig. Die Systemmoduldatei bleibt für einen erneuten Versuch erhalten.',
                'error'
            );
            xtc_redirect(xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit'));
            return;
        }

        $moduleFile = DIR_FS_ADMIN . 'includes/modules/system/bx_module_updater.php';
        if (!$this->secureDelete($moduleFile)) {
            $messageStack->add_session($moduleFile . ' konnte nicht gelöscht werden.', 'error');
            xtc_redirect(xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit'));
            return;
        }

        $messageStack->add_session('BX Module Updater erfolgreich entfernt.', 'success');
        xtc_redirect(xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system'));
    }

    /**
     * Erzeugt die für das Selbstupdate konfigurierte Updater-Instanz.
     *
     * Die Instanz wird pro Controller-Objekt lazy erzeugt und wiederverwendet.
     * Repositorydaten und öffentlicher Signaturschlüssel stammen bevorzugt aus
     * der Registry. Fehlt dort der eigene Registry-Eintrag, wird für die
     * Rückwärtskompatibilität ein eingebetteter öffentlicher Fallback-Schlüssel
     * verwendet. allowed_paths begrenzt, welche Portabelpfade aus einem Release
     * überhaupt in diesen Shop geschrieben werden dürfen.
     *
     * Als aktuelle Version wird der höhere Wert aus Laufzeitversion und
     * gespeicherter modified-Konfiguration verwendet. Das verhindert einen
     * scheinbaren Downgrade, wenn Code-Dateien bereits aktualisiert wurden, die
     * Konfiguration jedoch noch kurzzeitig den älteren Wert enthält.
     *
     * @return BxGithubModuleUpdater Vollständig für bx-module-updater konfigurierte,
     *         wiederverwendbare Instanz.
     *
     * @sideeffect Lädt beim ersten Aufruf Registry-Konfigurationsdateien.
     */
    private function getGithubUpdater(): BxGithubModuleUpdater
    {
        if ($this->githubUpdater === null) {
            $modules = $this->getKnownModules();
            $myKey = $modules['bx_module_updater']['key'] ?? 'HoSlvK+2xyw5I3FgoyYjiRcwLwNWfgt4ffzZHRZMT+Q=';

            $this->githubUpdater = new BxGithubModuleUpdater([
                'owner'         => 'bx-codemaster',
                'repo'          => 'bx-module-updater',
                'module_name'   => 'bx-module-updater',
                'module_prefix' => 'BX_MODULE_UPDATER',
                'admin_dir'     => DIR_ADMIN,
                'public_key'    => $myKey,
                'allowed_paths' => [
                    'admin/classes/BX/Github',
                    'admin/images/icons/heading',
                    'admin/includes/classes/BX/Github',
                    'admin/includes/modules/system',
                    'lang/english/modules/system',
                    'lang/german/modules/system',
                ],
                'current_version' => version_compare(
                    $this->version,
                    MODULE_BX_MODULE_UPDATER_VERSION,
                    '>'
                ) ? $this->version : MODULE_BX_MODULE_UPDATER_VERSION,
            ]);
        }
        return $this->githubUpdater;
    }

    /**
     * Ermittelt installierte und nur per Dateisystem entdeckte BX-Systemmodule.
     *
     * Zunächst wird jeder Registry-Eintrag geprüft. Ein Eintrag wird nur als
     * installiert übernommen, wenn seine aus prefix gebildeten STATUS- und
     * VERSION-Konstanten existieren. Das optionale Sprachmodul wird anhand der
     * bereinigten Session-Sprache eingebunden, damit dessen TITLE-Konstante vor
     * dem Zusammenstellen der Anzeige verfügbar ist.
     *
     * Zusätzlich werden bx_*.php-Dateien im modified-Systemmodul-Verzeichnis
     * gesucht. Nicht registrierte Treffer erscheinen mit discovered=true und
     * Platzhalterwerten; damit macht das Dashboard fehlende Registry- oder
     * Updater-Konfiguration sichtbar, ohne solche Module fälschlich als
     * updatefähig zu behandeln.
     *
     * @return array<string, array{
     *     code: string,
     *     title: string,
     *     version: mixed,
     *     enabled: bool,
     *     prefix: string,
     *     owner: string,
     *     repo: string,
     *     public_key: string,
     *     updater_ok: bool,
     *     allowed_paths?: array<int, string>,
     *     discovered?: true
     * }> Nach Modulcode indexierte Darstellungen für die Admin-Oberfläche.
     *
     * @sideeffect Kann sprachbezogene PHP-Konfigurationsdateien mit include_once
     *             laden.
     */
    private function getInstalledModulesWithUpdater(): array {
        $modules = [];
        $knownModules = $this->getKnownModules();

        foreach ($knownModules as $code => $info) {
            $versionKey = 'MODULE_' . $info['prefix'] . '_VERSION';
            $statusKey  = 'MODULE_' . $info['prefix'] . '_STATUS';
            $titleKey   = 'MODULE_' . $info['prefix'] . '_TITLE';

            // NUR aufnehmen, wenn Modul wirklich installiert ist (Konstanten definiert)
            if (!defined($versionKey) || !defined($statusKey)) {
                continue; // Modul nicht installiert → überspringen
            }

            $language = $_SESSION['language'] ?? '';
            if (is_string($language) && preg_match('/^[a-zA-Z0-9_-]+$/', $language) === 1) {
                $languageFile = DIR_FS_LANGUAGES . $language . '/modules/system/' . $code . '.php';
                if (is_file($languageFile)) {
                    include_once($languageFile);
                }
            }

            $rawStatus = constant('MODULE_' . $info['prefix'] . '_STATUS');
            $val = strtolower(trim((string) $rawStatus));
            $enabled = in_array($val, ['true', '1', 'yes', 'on'], true);

            $modules[$code] = [
                'code'        => $code,
                'title'       => defined($titleKey) ? constant($titleKey) : $code,
                'version'     => constant($versionKey),
                'enabled'     => $enabled,
                'prefix'      => $info['prefix'],
                'owner'       => $info['owner'],
                'repo'        => $info['repo'],
                'public_key'  => $info['key'],
                'updater_ok'  => class_exists(BxGithubModuleUpdater::class),
                'allowed_paths' => $info['allowed_paths'] ?? [],
            ];
        }

        // Zusätzlich: Versuche Module per Dateisystem zu entdecken (nur als Hinweis)
        $moduleDir = DIR_FS_ADMIN . 'includes/modules/system/';
        if (is_dir($moduleDir)) {
            foreach (glob($moduleDir . 'bx_*.php') as $file) {
                $code = basename($file, '.php');
                if (!isset($modules[$code]) && $code !== 'bx_module_updater') {
                    $modules[$code] = [
                        'code'        => $code,
                        'title'       => $code,
                        'version'     => '?',
                        'enabled'     => false,
                        'prefix'      => 'UNKNOWN',
                        'owner'       => 'bx-codemaster',
                        'repo'        => $code,
                        'public_key'  => '',
                        'updater_ok'  => false,
                        'discovered'  => true,
                    ];
                }
            }
        }

        return $modules;
    }

    /**
     * Rendert den Selbstupdate-Hinweis des eingebetteten Updaters.
     *
     * Ohne installierbares Update wird ein Informationshinweis mit aktueller
     * Laufzeitversion und Refresh-Schaltfläche erzeugt. Liegt ein neuer
     * Release mit latest_version vor, wird stattdessen ein Warnhinweis mit den
     * zuvor in $properties vorbereiteten Update-/Refresh-Aktionen ausgegeben.
     *
     * Die Methode rendert nur bereits ermittelten Zustand und stößt selbst
     * keinen Netzwerkzugriff an. Vor der HTML-Einbettung werden dynamische
     * Versionswerte escaped.
     *
     * @return string HTML-Fragment mit Status und passenden Schaltflächen.
     */
    private function createSelfUpdateNotice(): string {
        if (
            $this->updateStatus === null
            || !$this->updateStatus['has_update']
            || empty($this->updateStatus['latest_version'])
        ) {
            // Kein Update: Nur Refresh-Button (aus properties oder neu)
            $refreshBtn = $this->properties['button_update'] ?? $this->createRefreshButton();
            return '<div class="messageStackInfo txta-c">'
                . '<strong>BX Module Updater v' . htmlspecialchars($this->version) . '</strong> — aktuell'
                . '<br>' . $refreshBtn
                . '</div>';
        }

        // Update verfügbar: properties['button_update'] enthält BEIDES (Update + Refresh)
        $buttons = $this->properties['button_update'] ?? $this->createUpdateButton($this->updateStatus['latest_version'], false) . $this->createRefreshButton();

        return '<div class="messageStackWarning txta-c">'
            . '<strong>BX Module Updater Update verfügbar: v' . htmlspecialchars($this->updateStatus['latest_version']) . '</strong>'
            . '<br>' . $buttons
            . '</div>';
    }

    /**
     * Rendert die Übersicht aller installierten oder entdeckten BX-Module.
     *
     * Jede Zeile zeigt Titel/Code, installierte Version, Aktivierungsstatus und
     * das Ergebnis eines eigenen, gekapselten Update-Checks. Ein
     * Konfigurationslink wird nur angeboten, wenn die Updater-Klasse geladen
     * und ein öffentlicher Schlüssel vorhanden ist. Rein automatisch erkannte
     * Module erhalten stattdessen einen erklärenden Hinweis.
     *
     * @return string Vollständige, im Admin-Stil formatierte HTML-Tabelle.
     *
     * @sideeffect Führt je registriertem, installierbarem Modul potenziell
     *             checkModuleUpdate() und damit gecachte API-Prüfungen aus.
     */
    private function createModuleOverview(): string {
        $modules = $this->getInstalledModulesWithUpdater();
        $updaterVersion = BxGithubModuleUpdater::VERSION;

        $html = '<h3>Installierte Module mit Updater-Integration</h3>';
        $html .= '<table class="tableConfig" style="width: 100%; margin-top: 10px;">';
        $html .= '<thead><tr class="dataTableHeadingRow">';
        $html .= '<th>Modul</th><th>Version</th><th>Status</th><th>Update</th><th>Aktionen</th>';
        $html .= '</tr></thead><tbody>';

        foreach ($modules as $mod) {
            $html .= '<tr class="dataTableRow">';
            $html .= '<td><strong>' . htmlspecialchars($mod['title']) . '</strong> (<code>' . htmlspecialchars($mod['code']) . '</code>)</td>';
            $html .= '<td>' . htmlspecialchars($mod['version']) . '</td>';
            $html .= '<td>' . ($mod['enabled'] ? '<span class="success">Aktiv</span>' : '<span class="error">Inaktiv</span>') . '</td>';

            // Update-Check für dieses Modul (falls Konfiguration vorhanden)
            $updateInfo = $this->checkModuleUpdate($mod);
            $html .= '<td>' . $updateInfo . '</td>';

            $html .= '<td>';
            if ($mod['updater_ok'] && !empty($mod['public_key'])) {
                $html .= '<a class="button btnbox txta-c" style="margin: 0;" href="' . xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $mod['code'] . '&action=edit') . '">Konfigurieren</a> ';
            }
            if (isset($mod['discovered'])) {
                $html .= '<span class="smallText">(Auto-entdeckt, Config fehlt)</span>';
            }
            $html .= '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody></table>';
        return $html;
    }

    /**
     * Prüft den gecachten Update-Status eines einzelnen Moduls und rendert ihn.
     *
     * Ohne öffentlichen Schlüssel oder VERSION-Konstante ist ein verlässlicher
     * Check nicht möglich; die Methode liefert dann "Keine Config". Andernfalls
     * wird ausschließlich der vorhandene Cache gelesen. Fehlende oder abgelaufene
     * Daten lösen bewusst keinen synchronen GitHub-Abruf im Seitenaufbau aus.
     *
     * Die Darstellung unterscheidet einen vollständig installierbaren Release,
     * einen neueren, aber noch unvollständig publizierten Release und den
     * aktuellen Stand. Erwartbare Laufzeitfehler werden in ein sicheres
     * HTML-Fehlersignal übersetzt, damit ein einzelnes Modul die gesamte
     * Übersicht nicht verhindert.
     *
     * @param array{
     *     prefix: string,
     *     owner: string,
     *     repo: string,
     *     public_key: string,
     *     allowed_paths?: array<int, string>
     * } $mod Normalisierte Modulbeschreibung aus getInstalledModulesWithUpdater().
     *
     * @return string Escaptes HTML-Fragment mit Status oder Fehlertext.
     *
     * @sideeffect Liest den modulspezifischen Release-Metadaten-Cache.
     */
    private function checkModuleUpdate(array $mod): string {
        if (empty($mod['public_key']) || !defined('MODULE_' . $mod['prefix'] . '_VERSION')) {
            return '<span class="smallText">Keine Config</span>';
        }

        try {
            $updater = new BxGithubModuleUpdater([
                'owner'         => $mod['owner'],
                'repo'          => $mod['repo'],
                'module_name'   => $mod['repo'],
                'module_prefix' => $mod['prefix'],
                'admin_dir'     => DIR_ADMIN,
                'public_key'    => $mod['public_key'],
                'allowed_paths'   => $mod['allowed_paths'],
                'current_version' => constant('MODULE_' . $mod['prefix'] . '_VERSION'),
                'cache_ttl_seconds' => 3600,
            ]);

            $status = $updater->getCachedUpdateStatus();
            if ($status === null) {
                return '<span class="smallText">Nicht geprüft</span>';
            }
            if (!empty($status['error'])) {
                return '<span class="error">Letzte Prüfung fehlgeschlagen</span>';
            }

            if ($status['has_update'] && !empty($status['zip_url']) && !empty($status['sha256'])) {
                return '<span class="warning">Update: v' . htmlspecialchars($status['latest_version']) . '</span>';
            } elseif ($status['has_update']) {
                return '<span class="smallText">Release prüfen...</span>';
            } else {
                return '<span class="success">Aktuell</span>';
            }
        } catch (Throwable $e) {
            return '<span class="error">Fehler: ' . htmlspecialchars($e->getMessage()) . '</span>';
        }
    }

    /**
     * Rendert Diagnosewerkzeuge und optional die gewählte Detailansicht.
     *
     * Erzeugt POST-Schaltflächen zum Leeren aller Caches und zum erzwungenen
     * Check sowie Links zum Audit-Log, zur Laufzeitdiagnose und zur
     * Schlüsselgenerierung. Der GET-Parameter view wählt genau eine ergänzende
     * Ausgabe; unbekannte Werte verändern die Darstellung nicht.
     *
     * @return string HTML der Werkzeugleiste und gegebenenfalls der Detailansicht.
     *
     * @sideeffect Beim View "security" wird pro Seitenaufruf ein neues
     *             Ed25519-Schlüsselpaar generiert.
     */
    private function createToolsSection(): string {
        $html = '<hr style="margin: 20px 0;">';
        $html .= '<h3>Werkzeuge & Diagnose</h3>';
        $html .= '<div style="display: flex; flex-direction: row; flex-wrap: nowrap; justify-content: flex-start; align-items: stretch; gap: 10px; margin: 10px 0;">';

        // Cache leeren - Button im Hauptform
        $html .= '<button type="submit" name="bx_updater_clear_cache" value="1" class="button btnbox txta-c" style="flex: 1 1 10%;" onclick="return confirm(\'Wirklich alle Updater-Caches leeren?\');">Cache leeren</button>';

        // Force-Check - Button im Hauptform
        $html .= '<button type="submit" name="bx_updater_force_check" value="1" class="button btnbox txta-c" style="flex: 1 1 10%;" onclick="return confirm(\'Force-Check für alle Module anstoßen?\');">Force-Check alle Module</button>';

        // Audit-Log
        $html .= '<a class="button btnbox txta-c" style="flex: 1 1 10%;" href="' . xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit&view=audit') . '">Audit-Log anzeigen</a>';

        // Updater-Info
        $html .= '<a class="button btnbox txta-c" style="flex: 1 1 10%;" href="' . xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit&view=info') . '">Updater-Info</a>';

        // Security-Keys
        $html .= '<a class="button btnbox txta-c" style="flex: 1 1 10%;" href="' . xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit&view=security') . '">Security-Keys generieren</a>';

        $html .= '</div>';

        // Audit-Log anzeigen falls angefordert
        if (($_GET['view'] ?? '') === 'audit') {
            $html .= $this->renderAuditLog();
        }
        if (($_GET['view'] ?? '') === 'info') {
            $html .= $this->renderUpdaterInfo();
        }
        if (($_GET['view'] ?? '') === 'security') {
            $html .= $this->generateSecurityKeys();
        }

        return $html;
    }

    /**
     * Liest und rendert das JSON-Lines-Audit-Log des Updater-Selbstmoduls.
     *
     * Die neuesten Einträge werden zuerst angezeigt. Nur gültige JSON-Arrays
     * werden ausgewertet; nicht auswertbare Zeilen werden übersprungen. Status,
     * Zeitstempel, Version, Anzahl geänderter Dateien und ein optionaler
     * Fehlertest werden dargestellt. Dynamische Textwerte werden escaped, bevor
     * sie in HTML übernommen werden.
     *
     * @return string Audit-Log-HTML oder ein Hinweis, wenn noch keine Logdatei
     *         vorhanden ist.
     *
     * @sideeffect Liest update-audit.log vollständig in den Speicher.
     */
    private function renderAuditLog(): string {
        $cacheDir = DIR_FS_CATALOG . 'cache/bx_github_updater/bx-module-updater/';
        $logFile = $cacheDir . 'update-audit.log';

        $html = '<h4>Audit-Log (bx-module-updater)</h4>';
        if (is_file($logFile)) {
            $lines = file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $html .= '<div style="max-height: 400px; overflow: auto; background: #f8f8f8; padding: 10px; font-family: monospace; font-size: 12px;">';
            foreach (array_reverse($lines) as $line) {
                $entry = json_decode($line, true);
                if (is_array($entry)) {
                    $color = $entry['success'] ? '#2e7d32' : '#c62828';
                    $html .= '<div style="border-bottom: 1px solid #ddd; padding: 5px;">';
                    $html .= '<span style="color: ' . $color . ';">[' . ($entry['success'] ? 'OK' : 'FAIL') . ']</span> ';
                    $html .= '<span>' . htmlspecialchars($entry['timestamp'] ?? '') . '</span> ';
                    $html .= '<span>v' . htmlspecialchars($entry['version'] ?? '') . '</span> ';
                    $html .= '<span>' . (int) ($entry['changed_files'] ?? 0) . ' Dateien</span> ';
                    if (!empty($entry['error'])) {
                        $html .= '<span style="color: #c62828;">| ' . htmlspecialchars($entry['error']) . '</span>';
                    }
                    $html .= '</div>';
                }
            }
            $html .= '</div>';
        } else {
            $html .= '<p class="smallText">Kein Audit-Log vorhanden.</p>';
        }
        $html .= '<p><a class="button btnbox txta-c" href="' . xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit') . '">Zurück</a></p>';
        return $html;
    }

    /**
     * Rendert eine tabellarische Diagnose der Laufzeitumgebung.
     *
     * Angezeigt werden PHP-Version, Verfügbarkeit der für den Updateprozess
     * notwendigen Erweiterungen cURL, ZIP und Sodium, die Updater-Version sowie
     * die effektiven Cache-, Admin- und Shop-Pfade. Die Ausgabe dient der
     * Fehlersuche in abweichenden Apache-/CLI-Konfigurationen und verändert
     * keinen Zustand.
     *
     * @return string Escaptes HTML mit den Diagnosewerten und einem Zurück-Link.
     */
    private function renderUpdaterInfo(): string {
        $html = '<h4>Updater-Diagnose</h4>';
        $html .= '<table class="tableConfig" style="width: 100%;">';
        $html .= '<tbody>';

        $checks = [
            'PHP Version' => PHP_VERSION,
            'ext-curl' => extension_loaded('curl') ? '✓' : '✗ FEHLT',
            'ext-zip' => class_exists('ZipArchive') ? '✓' : '✗ FEHLT',
            'ext-sodium' => extension_loaded('sodium') ? '✓' : '✗ FEHLT',
            'Updater Version' => BxGithubModuleUpdater::VERSION,
            'Cache-Verzeichnis' => DIR_FS_CATALOG . 'cache/bx_github_updater/',
            'Admin-Verzeichnis' => DIR_ADMIN,
            'Shop-Root' => DIR_FS_CATALOG,
        ];

        foreach ($checks as $label => $value) {
            $html .= '<tr class="dataTableRow"><td><strong>' . htmlspecialchars($label) . '</strong></td><td>' . htmlspecialchars((string) $value) . '</td></tr>';
        }

        $html .= '</tbody></table>';
        $html .= '<p><a class="button btnbox txta-c" href="' . xtc_href_link(FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=edit') . '">Zurück</a></p>';
        return $html;
    }

    /**
     * Löscht bekannte zwischengespeicherte Updater-Fehler- und Release-Daten.
     *
     * Unterhalb von cache/bx_github_updater/ werden ausschließlich Dateien mit
     * dem Namen release.json beziehungsweise migration-error.json in direkt
     * untergeordneten Modulverzeichnissen entfernt. Audit-Logs, installierte
     * Manifeste, Backups und andere unbekannte Dateien bleiben bewusst erhalten.
     *
     * Fehler beim Entfernen werden derzeit nicht einzeln ausgewertet. Der
     * nachfolgende Aufrufer meldet den Abschluss der Aktion als Erfolg, sofern
     * diese Methode ohne ausbrechende Ausnahme zurückkehrt.
     *
     * @return void
     *
     * @sideeffect Löscht passende Cachedateien im Dateisystem.
     */
    private function clearAllCaches(): void {
        $baseCacheDir = DIR_FS_CATALOG . 'cache/bx_github_updater/';
        if (is_dir($baseCacheDir)) {
            foreach (glob($baseCacheDir . '*/release.json') as $file) {
                @unlink($file);
            }
            foreach (glob($baseCacheDir . '*/migration-error.json') as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * Erzwingt für alle prüfbaren, registrierten Module eine Neuabfrage.
     *
     * Unvollständig konfigurierte Module und nur per Dateisystem entdeckte
     * Einträge werden übersprungen. Für jeden übrigen Eintrag wird eine
     * kurzlebig gecachte Updater-Instanz erzeugt und checkForUpdate(true)
     * aufgerufen. Ein Fehler eines einzelnen Moduls wird protokolliert; dadurch
     * kann die Schleife die verbleibenden Module weiter prüfen.
     *
     * @return void
     *
     * @sideeffect Kann GitHub-API, Release- und Fehler-Caches verwenden und
     *             Fehlermeldungen über error_log() schreiben.
     */
    private function forceCheckAllModules(): void {
        $modules = $this->getInstalledModulesWithUpdater();
        foreach ($modules as $mod) {
            if (empty($mod['public_key']) || !defined('MODULE_' . $mod['prefix'] . '_VERSION')) {
                continue;
            }
            try {
                $updater = new BxGithubModuleUpdater([
                    'owner'           => $mod['owner'],
                    'repo'            => $mod['repo'],
                    'module_name'     => $mod['repo'],
                    'module_prefix'   => $mod['prefix'],
                    'admin_dir'       => DIR_ADMIN,
                    'public_key'      => $mod['public_key'],
                    'allowed_paths'   => $mod['allowed_paths'],
                    'current_version' => constant('MODULE_' . $mod['prefix'] . '_VERSION'),
                    'cache_ttl_seconds' => 60,
                ]);
                $updater->checkForUpdate(true);
            } catch (Throwable $e) {
                error_log('BX Module Updater Force-Check failed for ' . $mod['code'] . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * Erzeugt einen Bestätigungsbutton für das Selbstupdate.
     *
     * Mit $standaloneForm=true wird ein eigenständiges Formular erzeugt, das den
     * custom()-Endpunkt des Systemmoduls anspricht. Mit false wird stattdessen
     * nur ein Submit-Button für ein bereits vorhandenes Hauptformular mit
     * name=bx_updater_action ausgegeben. Diese Unterscheidung ist wichtig, weil
     * mehrere verschachtelte HTML-Formulare im Browser unzuverlässig behandelt
     * werden.
     *
     * Sowohl die Bestätigung als auch die Buttonbeschriftung stammen aus den
     * lokalisierten Konstanten. Die Versionsangabe wird passend für HTML und
     * JavaScript-Attributkontext maskiert.
     *
     * @param string $version Zu installierende bzw. im Dialog angezeigte Version.
     * @param bool $standaloneForm Ob ein eigenes Formular um den Button erzeugt
     *        werden soll.
     *
     * @return string HTML-Button, optional einschließlich Formular und Zeilenumbruch.
     */
    private function createUpdateButton(string $version, bool $standaloneForm): string {
        $formStart   = '';
        $formEnd     = '';
        $actionField = ' name="bx_updater_action" value="install"';
        if ($standaloneForm) {
            $formStart = xtc_draw_form('bx_module_updater_update', FILENAME_MODULE_EXPORT, 'set=system&module=' . $this->code . '&action=custom');
            $formEnd = '</form>';
            $actionField = '';
        }
        return $formStart
            . ($standaloneForm ? xtc_draw_hidden_field('bx_updater_action', 'install') : '')
            . '<button type="submit"' . $actionField . ' class="button bx-update" onclick="return confirm(\''
            . sprintf(MODULE_BX_MODULE_UPDATER_UPDATE_CONFIRM, htmlspecialchars($version, ENT_QUOTES, 'UTF-8'))
            . '\');">'
            . sprintf(MODULE_BX_MODULE_UPDATER_UPDATE_BUTTON, htmlspecialchars($version, ENT_QUOTES, 'UTF-8'))
            . '</button>' . $formEnd . '<br>';
    }

    /**
     * Erzeugt den Link für eine erzwungene Aktualisierung des Update-Status.
     *
     * Der lokalisierte Text wird, falls verfügbar, aus
     * MODULE_BX_MODULE_UPDATER_UPDATE_CHECK gelesen. Der Link erhält alle
     * vorhandenen GET-Parameter mit Ausnahme eines früheren
     * bx_updater_refresh-Werts und setzt diesen anschließend auf 1. Damit kehrt
     * der Benutzer in denselben Modulkontext zurück und umgeht beim nächsten
     * Konstruktorlauf den Release-Cache.
     *
     * @return string Escaptes HTML-Linkfragment für den Refresh.
     */
    private function createRefreshButton(): string {
        $label = defined('MODULE_BX_MODULE_UPDATER_UPDATE_CHECK')
            ? MODULE_BX_MODULE_UPDATER_UPDATE_CHECK
            : 'Jetzt prüfen';
        return '<a class="button btnbox" href="'
            . xtc_href_link(FILENAME_MODULE_EXPORT, xtc_get_all_get_params(['bx_updater_refresh']) . 'bx_updater_refresh=1')
            . '" style="width: auto; display: inline-block;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
    }

    /**
     * Löscht eine Datei oder ein Verzeichnis rekursiv unter Sicherheitsprüfungen.
     *
     * Ein nicht vorhandener Pfad gilt als bereits erfolgreich gelöscht. Vor der
     * Löschung wird der kanonische reale Pfad ermittelt. Der Admin-Stamm selbst,
     * der Dateisystemstamm, nicht auflösbare Pfade, nicht schreibbare Einträge
     * und Links werden abgefangen. Normale Dateien und Verzeichnislinks werden
     * mit unlink() entfernt. Echte Verzeichnisse werden Bottom-up mithilfe von
     * RecursiveDirectoryIterator abgetragen.
     *
     * Diese Methode ist auf bekannte, vom Modul verwaltete Deinstallationspfade
     * ausgelegt; sie ist keine allgemeine "Pfade löschen"-Schnittstelle. Der
     * Rückgabewert false zeigt an, dass der übergebene Pfad nicht vollständig
     * entfernt werden konnte oder eine Schutzbedingung gegriffen hat.
     *
     * @param string $path Absoluter oder relativ zum Prozess gültiger Zielpfad.
     *
     * @return bool True, wenn der Zielpfad entfernt wurde oder bereits fehlte.
     *
     * @sideeffect Löscht Dateien und Verzeichnisse dauerhaft.
     */
    private function secureDelete(string $path): bool {
        if (!file_exists($path)) return true;
        $realPath  = realpath($path);
        $adminRoot = realpath(DIR_FS_ADMIN);
        if (empty($realPath) || empty($adminRoot)) return false;
        if ($realPath === $adminRoot || $realPath === DIRECTORY_SEPARATOR) return false;
        if (!is_writable($realPath)) return false;
        if (!is_dir($realPath) || is_link($realPath)) return unlink($realPath);
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($realPath, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($iterator as $item) {
                $itemPath = $item->getRealPath();
                if (!is_writable($itemPath)) return false;
                if ($item->isDir() && !$item->isLink()) {
                    if (!rmdir($itemPath)) return false;
                } else {
                    if (!unlink($itemPath)) return false;
                }
            }
        } catch (UnexpectedValueException) {
            return false;
        }
        return rmdir($realPath);
    }

    /**
     * Generiert und rendert ein neues Ed25519-Schlüsselpaar für Release-Signaturen.
     *
     * libsodium erzeugt den 64-Byte-Geheimschlüssel und den 32-Byte-Public-Key.
     * Beide werden ausschließlich für die HTML-Ausgabe Base64-codiert. Der
     * öffentliche Schlüssel gehört in den key-Wert der Modul-Registry; der
     * private Schlüssel gehört als GitHub-Secret BX_RELEASE_SIGNING_KEY in den
     * geschützten Release-Workflow.
     *
     * Wichtig: Jeder Seitenaufruf erzeugt ein neues, eigenständiges Paar. Eine
     * einmal veröffentlichte Registry darf nicht mit einem anderen Public-Key
     * gemischt werden, sonst lassen sich frühere signierte Releases nicht mehr
     * verifizieren. Der private Schlüssel darf niemals gespeichert oder geteilt
     * werden.
     *
     * @return string HTML mit Base64-kodiertem privaten und öffentlichen Schlüssel.
     *
     * @throws SodiumException Falls libsodium das Schlüsselpaar nicht erzeugen kann.
     */
    private function generateSecurityKeys(): string {
        $keypair = sodium_crypto_sign_keypair();
        $secret  = sodium_crypto_sign_secretkey($keypair);
        $public  = sodium_crypto_sign_publickey($keypair);

        $privateB64 = base64_encode($secret);
        $publicB64  = base64_encode($public);

        $html = '<p>PRIVATE (GitHub Secret BX_RELEASE_SIGNING_KEY):<br>'
               . htmlspecialchars($privateB64, ENT_QUOTES, 'UTF-8') . '</p>'
               . '<p>PUBLIC (KNOWN_MODULES[\'MODULE_NAME\'][\'key\']):<br>'
               . htmlspecialchars($publicB64, ENT_QUOTES, 'UTF-8') . '</p>';

        return $html;
    }

    /**
     * Liefert das gemeinsame Verzeichnis der BX-Registry und Modulkonfigurationen.
     *
     * Der Pfad wird aus dem bei modified variablen Admin-Verzeichnis gebildet,
     * damit umbenannte Administrationsverzeichnisse unterstützt werden.
     *
     * @return string Absoluter Verzeichnispfad mit abschließendem Pfadseparator.
     */
    private function getConfigDir(): string
    {
        return DIR_FS_ADMIN . 'includes/extra/bx_config/';
    }

    /**
     * Lädt und normalisiert alle konfigurierten BX-Moduldefinitionen.
     *
     * Die zentrale bx_module_registry.php muss ein Array Modulcode => relative
     * Konfigurationsdatei liefern. Jede vorhandene Datei wird relativ zu
     * getConfigDir() eingebunden. Nur Array-Rückgaben werden übernommen; dabei
     * wird dem Eintrag der Registry-Code zusätzlich als code-Schlüssel zugewiesen.
     * Fehlt die Registry, gibt die Methode ein leeres Array zurück.
     *
     * Die vollständig aufgebaute Registry wird pro PHP-Prozess statisch gecacht,
     * um wiederholtes include und Parsen in Konstruktor, Übersicht und
     * Schlüsselauswahl zu vermeiden. Ein leeres oder unvollständiges
     * Zwischenergebnis wird dagegen nicht gecacht und kann bei einem weiteren
     * Aufruf erneut geladen werden.
     *
     * @return array<string, array<string, mixed>> Nach Registry-Code indizierte
     *         Module einschließlich Code und eingebetteter Konfiguration.
     *
     * @sideeffect Bindet Registry- und modulbezogene PHP-Konfigurationsdateien ein.
     */
    private function getKnownModules(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;

        $registryPath = $this->getConfigDir() . 'bx_module_registry.php';
        if (!is_file($registryPath)) {
            return [];
        }

        $registry = include $registryPath;
        $modules = [];
        $configDir = $this->getConfigDir();

        foreach ($registry as $code => $relPath) {
            $fullPath = $configDir . $relPath;
            if (is_file($fullPath)) {
                $config = include $fullPath;
                if (is_array($config)) {
                    $modules[$code] = $config;
                    $modules[$code]['code'] = $code;
                }
            }
        }

        return $cache = $modules;
    }
}