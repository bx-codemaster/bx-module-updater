<?php

declare(strict_types=1);

/**
 * Abstrakte Basisklasse für modulspezifische Datenbankmigrationen.
 *
 * AUFGABE
 * =======
 * Diese Klasse bündelt wiederkehrende, datenbankbezogene Grundfunktionen, die
 * konkrete Produktmodule für die Aktualisierung ihres Schemas benötigen. Sie
 * vergleicht Versionsgrenzen, prüft vorhandene Tabellen, Spalten, Indizes und
 * Konfigurationseinträge und stellt eine sichere Methode zum Zitieren von
 * SQL-Identifikatoren bereit.
 *
 * Die Klasse führt selbst keine Migration aus und verändert kein Schema.
 * Produktmodule sollen von ihr erben und in einer eigenen öffentlichen oder
 * statischen migrate()-Methode versionierte Migrationsblöcke implementieren.
 * Der Methodenname migrate() ist derzeit lediglich eine Konvention der
 * Basisklasse und keine abstrakt erzwungene Methodensignatur.
 *
 * EMPFOHLENER VERWENDUNGSABLAUF
 * =============================
 * 1. Die Ausgangs- und Zielversion des installierten Moduls bestimmen.
 * 2. crossesVersion() für jede bekannte Migrationsversion aufrufen.
 * 3. Vor jedem SQL-DDL-Schritt schema- bzw. konfigurationsbezogene Prüfungen
 *    verwenden, damit eine unterbrochene oder wiederholte Migration sicher
 *    erneut ausgeführt werden kann.
 * 4. Tabellen-, Spalten- und Indexnamen über quoteIdentifier() in SQL einfügen.
 * 5. Datenwerte weiterhin über die modified-Funktion xtc_db_input() maskieren.
 *
 * Ein typischer Aufruf sieht logisch wie folgt aus:
 *
 *   if (self::crossesVersion($fromVersion, $toVersion, '1.2.0')) {
 *       if (!self::columnExists('beispiel_tabelle', 'neue_spalte')) {
 *           xtc_db_query(
 *               'ALTER TABLE ' . self::quoteIdentifier('beispiel_tabelle')
 *               . ' ADD `neue_spalte` VARCHAR(255) NULL'
 *           );
 *       }
 *   }
 *
 * IDEMPOTENZ UND TRANSAKTIONEN
 * ===========================
 * Datenbankmigrationen müssen idempotent formuliert werden: Ein wiederholter
 * Ablauf darf weder vorhandene Spalten/Tabellen nochmals anlegen noch Daten
 * doppelt einfügen. Die Prüfmethoden dieser Klasse unterstützen diesen Ansatz,
 * bilden aber selbst keine Transaktion und verhindern auch keine Race Condition
 * zwischen zwei gleichzeitig laufenden Administratoranfragen.
 *
 * SQL-DDL wie ALTER TABLE kann von MySQL implizit committen. Eine einzelne
 * Datenbanktransaktion kann daher nicht zuverlässig Dateisystem-Änderungen des
 * Updaters und sämtliche Migrationsschritte gemeinsam atomar zurücksetzen.
 * Die konkrete Migration muss eigene Transaktionen dort verwenden, wo dies
 * sinnvoll ist, und nach einem Teilabbruch erneut sicher ausführbar bleiben.
 *
 * DATENBANKVERTRAG
 * ================
 * Die Klasse setzt eine laufende modified-Shop-Datenbank und die modified-/
 * xt:Commerce-Helfer xtc_db_query(), xtc_db_input(), xtc_db_num_rows() und
 * xtc_db_fetch_array() voraus. tableExists() und columnExists() prüfen die
 * aktuell über die Verbindung ausgewählte Datenbank. configurationExists() und
 * nextConfigurationSortOrder() arbeiten gegen TABLE_CONFIGURATION.
 *
 * Datenbanktabellen können je nach Shop über ihren tatsächlichen, bereits
 * aufgelösten Namen angegeben werden. quoteIdentifier() akzeptiert ausschließlich
 * Buchstaben, Ziffern und Unterstriche; der daraus gewonnene Schutz gilt nur für
 * Identifier. Literale Werte, insbesondere Benutzereingaben, müssen weiterhin
 * als Datenwerte maskiert und niemals als Identifier behandelt werden.
 *
 * FEHLERVERHALTEN
 * ===============
 * Existenzprüfungen liefern false, wenn die zugrunde liegende Abfrage kein
 * Ergebnisressourcen-Objekt zurückgibt. Fehler der modified-Datenbankschicht
 * werden damit nicht in neue eigene Ausnahmetypen übersetzt. Aufrufer sollten
 * diese booleschen Prüfergebnisse daher nicht mit einer umfassenden
 * Datenbank-Gesundheitsprüfung verwechseln. Ungültige Identifier werden dagegen
 * ausdrücklich mit InvalidArgumentException abgewiesen.
 *
 * @package    BX\Github
 * @author     Axel Benkert <mail@bx-coding.de>
 * @copyright  2026-present BX Coding
 * @license    GNU General Public License, version 2 or later
 * @link       https://github.com/bx-codemaster/bx-module-updater
 * @since      1.1.0
 * @requires   PHP >= 8.0
 * @requires   modified-Datenbankhelfer und aktive Shop-Datenbankverbindung
 *
 * @see BxGithubModuleUpdater Die Klasse, die Paketupdates und optionale
 *      Migrations-Callbacks orchestriert.
 */
abstract class BxModuleMigration
{
    /**
     * Prüft, ob ein Versionssprung eine bestimmte Migration einschließt.
     *
     * Die Untergrenze ist exklusiv und die Obergrenze inklusiv. Eine Migration für
     * beispielsweise 1.2.0 wird bei 1.1.9 -> 1.2.0 sowie 1.1.9 -> 2.0.0 ausgeführt,
     * nicht jedoch bei 1.2.0 -> 1.3.0. Diese Semantik macht versionierte
     * Migrationsblöcke für jeden Upgrade-Pfad genau einmal relevant.
     *
     * PHPs version_compare() verarbeitet Versions- und Prä-Release-Bestandteile;
     * die Methode validiert selbst keine SemVer-Eingabe. Die konkrete Migrations-
     * klasse muss daher konsistente Versionswerte aus ihrer Modulkonfiguration
     * oder aus dem Updater übergeben.
     *
     * @param string $fromVersion Ausgangsversion als exklusive untere Grenze.
     * @param string $toVersion Zielversion als inklusive obere Grenze.
     * @param string $migrationVersion Versionspunkt, an dem die Migration eingeführt wurde.
     *
     * @return bool True genau dann, wenn
     *         fromVersion < migrationVersion <= toVersion gilt.
     */
    protected static function crossesVersion(string $fromVersion, string $toVersion, string $migrationVersion): bool
    {
        return version_compare($fromVersion, $migrationVersion, '<')
            && version_compare($toVersion, $migrationVersion, '>=');
    }

    /**
     * Prüft, ob eine Tabelle in der aktuell ausgewählten Datenbank existiert.
     *
     * SHOW TABLES LIKE wird mit der durch xtc_db_input() maskierten Tabellen-
     * bezeichnung ausgeführt. Das Muster darf daher die LIKE-Sonderzeichen % und
     * _ enthalten und wird nicht als vollständige Tabellenkennung validiert. Für
     * eine exakte technische Prüfung sollte der Aufrufer daher den literal gültigen
     * Tabellennamen ohne solche Wildcards übergeben.
     *
     * @param string $table Vollständiger, von modified erwarteter Tabellenname.
     *        Ein separater Tabellenpräfix wird von dieser Methode nicht entfernt
     *        oder hinzugefügt.
     *
     * @return bool True, wenn die Abfrage erfolgreich war und mindestens eine
     *         passende Tabellenzeile geliefert hat; andernfalls false.
     *
     * @sideeffect Führt eine lesende SHOW-TABLES-Abfrage aus.
     */
    protected static function tableExists(string $table): bool
    {
        $query = xtc_db_query(
            "SHOW TABLES LIKE '" . xtc_db_input($table) . "'"
        );

        return $query && xtc_db_num_rows($query) > 0;
    }

    /**
     * Prüft, ob eine Spalte in einer Tabelle der aktuellen Datenbank existiert.
     *
     * Die Abfrage verwendet INFORMATION_SCHEMA.COLUMNS, begrenzt sich auf
     * DATABASE(), TABLE_NAME und COLUMN_NAME und liest höchstens eine Zeile.
     * Tabellen- und Spaltenname werden als Stringwerte maskiert; quoteIdentifier()
     * ist hier weder nötig noch zulässig.
     *
     * @param string $table Exakter Tabellenname in der aktuellen Datenbank.
     * @param string $column Exakter Spaltenname.
     *
     * @return bool True bei vorhandener Spalte, sonst false.
     *
     * @sideeffect Führt eine lesende INFORMATION_SCHEMA-Abfrage aus.
     */
    protected static function columnExists(string $table, string $column): bool
    {
        $query = xtc_db_query(
            "SELECT 1
             FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = '" . xtc_db_input($table) . "'
               AND COLUMN_NAME = '" . xtc_db_input($column) . "'
             LIMIT 1"
        );

        return $query && xtc_db_num_rows($query) > 0;
    }

    /**
     * Prüft, ob ein benannter Index auf einer Tabelle existiert.
     *
     * Der Tabellenname wird als SQL-Identifier über quoteIdentifier() eingebaut.
     * Der gesuchte Indexname wird als Datenwert maskiert und mit der Spalte
     * Key_name aus SHOW INDEX verglichen. Dadurch gilt sowohl PRIMARY als auch
     * jeder gewöhnliche oder eindeutige Index als Treffer, sofern sein Name
     * exakt übereinstimmt.
     *
     * @param string $table Tabellen-Identifier; nur Buchstaben, Ziffern und
     *        Unterstriche sind erlaubt.
     * @param string $index Exakter MySQL-Indexname aus Key_name.
     *
     * @return bool True, wenn SHOW INDEX erfolgreich mindestens einen passenden
     *         Indexdatensatz liefert.
     *
     * @throws InvalidArgumentException Wenn $table kein sicher zitierbarer
     *         SQL-Identifier ist.
     * @sideeffect Führt eine lesende SHOW-INDEX-Abfrage aus.
     */
    protected static function indexExists(string $table, string $index): bool
    {
        $query = xtc_db_query(
            'SHOW INDEX FROM ' . self::quoteIdentifier($table)
            . " WHERE Key_name = '" . xtc_db_input($index) . "'"
        );

        return $query && xtc_db_num_rows($query) > 0;
    }

    /**
     * Prüft, ob ein Konfigurationsschlüssel in modified vorhanden ist.
     *
     * Die Abfrage ist auf TABLE_CONFIGURATION beschränkt und prüft
     * configuration_key exakt auf den maskierten Wert. Der gespeicherte
     * configuration_value, Aktivierungsstatus oder die Gruppenzugehörigkeit sind
     * dabei unerheblich: Ein vorhandener Datensatz gilt unabhängig vom Inhalt
     * bereits als installiert.
     *
     * @param string $key Vollständiger configuration_key, etwa MODULE_X_VERSION.
     *
     * @return bool True bei mindestens einem passenden Konfigurationsdatensatz.
     *
     * @sideeffect Führt eine lesende Konfigurationsabfrage aus.
     */
    protected static function configurationExists(string $key): bool
    {
        $query = xtc_db_query(
            "SELECT configuration_id
             FROM " . TABLE_CONFIGURATION . "
             WHERE configuration_key = '" . xtc_db_input($key) . "'
             LIMIT 1"
        );

        return $query && xtc_db_num_rows($query) > 0;
    }

    /**
     * Liefert die Konfigurationsgruppen-ID für die konkrete Migrationsklasse.
     *
     * Die Basisklasse kennt weder den Modulpräfix noch die tatsächlich verwendeten
     * Konfigurationsschlüssel. Sie liefert daher bewusst null. Eine Unterklasse,
     * die configurationExists() oder nextConfigurationSortOrder() für ihre
     * Installation nutzt, sollte diese Methode überschreiben und die eigene
     * Gruppe aus bekannten modulspezifischen Schlüsseln ermitteln.
     *
     * Diese Methode ist kein abstract-Hook, damit Migrationsklassen, die keine
     * Konfigurationsgruppe benötigen, sie nicht implementieren müssen.
     *
     * @return int|null Gruppen-ID des Moduls oder null, wenn keine Gruppe bestimmt
     *         werden kann beziehungsweise die Basismethode verwendet wird.
     */
    protected static function configurationGroupId(): ?int
    {
        // In der Kindklasse mit den modulspezifischen Konfigurationsschlüsseln überschreiben.
        return null;
    }

    /**
     * Ermittelt die nächste Sortierposition innerhalb einer Konfigurationsgruppe.
     *
     * MAX(sort_order) wird ausschließlich für die angegebene Gruppe gelesen.
     * COALESCE stellt bei einer leeren Gruppe den Nullwert 0 bereit. Das Ergebnis
     * ist die kleinste Position direkt oberhalb des höchsten vorhandenen Werts
     * und nicht die kleinste unbenutzte Lücke. Für die folgenden Einfüge-
     * Operationen muss $groupId eine verifizierte Gruppenkennung sein.
     *
     * @param int $groupId Vorhandene configuration_group_id.
     *
     * @return int Höchste aktuelle sort_order plus eins; mindestens 1 bei einer
     *         leeren oder nicht vorhandenen Gruppe.
     *
     * @sideeffect Führt eine lesende Konfigurationsabfrage aus.
     */
    protected static function nextConfigurationSortOrder(int $groupId): int
    {
        $query = xtc_db_query(
            "SELECT COALESCE(MAX(sort_order), 0) AS max_sort_order
             FROM " . TABLE_CONFIGURATION . "
             WHERE configuration_group_id = " . (int) $groupId
        );
        $row = $query ? xtc_db_fetch_array($query) : [];

        return ((int) ($row['max_sort_order'] ?? 0)) + 1;
    }

    /**
     * Validiert und setzt einen SQL-Identifier sicher in Backticks.
     *
     * Diese Methode ist ausschließlich für Tabellen-, Spalten- oder Indexnamen
     * vorgesehen. Zugelassen sind ASCII-Buchstaben, Ziffern und Unterstriche,
     * während der erste Charakter zusätzlich nicht besonders beschränkt wird.
     * Bereits mit Backticks versehene Werte, Punktnotation wie schema.tabelle,
     * Bindestriche, Leerzeichen und sonstige Sonderzeichen werden verworfen.
     * Das Ergebnis ist beispielsweise `beispiel_tabelle`.
     *
     * Die Methode ersetzt kein Maskieren von SQL-Datenwerten. Werte wie
     * Konfigurationsschlüssel, Suchbegriffe oder Versionen gehören in
     * xtc_db_input() oder ein anderes vorbereitetes Statement.
     *
     * @param string $identifier Unmaskierter, alleiniger Tabellen-/Spalten-/Indexname.
     *
     * @return string Validierter, mit Backticks umschlossener SQL-Identifier.
     *
     * @throws InvalidArgumentException Bei leeren oder Zeichen außerhalb von
     *         A-Z, a-z, 0-9 und Unterstrich.
     */
    protected static function quoteIdentifier(string $identifier): string
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $identifier) !== 1) {
            throw new InvalidArgumentException('Invalid database identifier: ' . $identifier);
        }

        return '`' . $identifier . '`';
    }
}