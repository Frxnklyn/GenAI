# Referenz der Agenten-Tools

[English](../../../../AI/Tools/index.md)

Tools ermöglichen es einem Agenten, während der Verarbeitung einer Anfrage Informationen abzurufen oder eine klar begrenzte Aktion auszuführen. Anders als Concepts werden Tools beim Erstellen des Prompts nicht automatisch ausgewertet. Das Modell entscheidet anhand der aktuellen Frage, der Tool-Beschreibung und der Anweisungen des Agenten, ob es sie aufruft.

Verwenden Sie ein Tool für Informationen, die zu detailliert, zu veränderlich oder zu aufwendig sind, um sie in jeden Prompt aufzunehmen. Ein gutes Tool besitzt genau eine klar definierte Aufgabe, eng begrenzte Berechtigungen und eine Beschreibung, aus der das Modell erkennt, welche Unsicherheit der Aufruf beseitigen kann. Diese Seite dokumentiert alle derzeit von `axenox.GenAI` bereitgestellten Tool-Prototypen und erläutert, wann und wie sie verwendet werden.

## Ergebnisse, Fehler und Monitoring

Tool-Ergebnisse mit JSON-Datentyp werden in Markdown-Nachrichten und System-Prompt-Concepts
als eingeruecktes, mehrzeiliges JSON angezeigt. Rohwerte, direkte LLM-Tool-Antworten und gespeicherte Tool-Aufrufergebnisse
bleiben unveraendert. Diagnosen werden nach der Formatierung angehaengt; leere oder
ungueltige JSON-Ausgaben werden unveraendert angezeigt.
Tool-Nachrichten verwenden den schnellen, nicht verlustfreien Standard von
`JsonDataType::prettify()`. Die Anzeige kann Zahlen und Escapes normalisieren oder
doppelte Schluessel zusammenfassen. Fuer exakte Daten ist der gespeicherte Rohwert
massgeblich. Werte, die PHP nicht erneut kodieren kann, etwa ueberlaufende Zahlen,
loesen einen Formatierungsfehler aus. Die verlustfreie Formatierung wird fuer
Tool-Nachrichten bewusst nicht verwendet: Sie war in einem lokalen PHP-8.2-Benchmark
ungefaehr 5-6 Mal langsamer.

Agenten und MCP verwenden denselben Tool-Lebenszyklus des konfigurierten Handlers. Der Batch
wird vor der Ausfuehrung gespeichert; Einzelaufrufe unmittelbar vor und nach jedem Aufruf.
Fehler im Before-Event verhindern diesen Aufruf; Fehler im After-Event erhalten das Ergebnis.
Protokollierungs- oder Auslieferungsfehler loesen keine automatischen Tool-Wiederholungen aus.

Ergebnisse behalten vollstaendigen Text, Datentyp, Zusatzanweisungen und geordnete Fehler- und
Warnmeldungen. Jede Diagnose ab `ERROR` macht das Ergebnis fehlgeschlagen; reine Warnungen
gelten als erfolgreich. Abgewiesene Aufrufe gelten auch bei einer korrigierenden Warnung als
fehlgeschlagen. Fehlgeschlagene Ergebnisse bleiben an LLM oder MCP-Client auslieferbar.

Die kombinierte Nachricht dient der Rekonstruktion; Einzeldatensaetze dienen Detailansicht
und Statistik. Fehlende Details ersetzen keine gespeicherten Ergebnisse. Das Monitoring darf
begrenzte Vorschauen zeigen; die vollstaendige Ausgabe bleibt in den Nachrichtendaten.
Eine automatische Loeschung oder Ablaufzeit wird nicht eingefuehrt.

Tool-Implementierungen erzeugen `AiToolResultString` mit Workbench und Wert, nicht mit einem
lebenden Tool oder Aufrufargumenten. Ergebnis-UXON enthaelt `class`, Datentyp `type`, `value`,
`failed`, `appendix`, `errors` und `warnings`. Nur unterstuetzte Ergebnisklassen werden
rekonstruiert. Gespeicherte Diagnosen benoetigen weder Exceptions noch die alte Tool-Konfiguration.

`AiToolResultInterface::getAttachments()` liefert die Dateien eines einzelnen Tool-Aufrufs
oder ein leeres Array. Dateien werden beim Erzeugen von `AiToolResultString` uebergeben;
eigene Ergebnisimplementierungen muessen `getAttachments()` implementieren. In der laufenden
Conversation werden die urspruenglichen Dateiobjekte verwendet, beim erneuten Laden die
gespeicherten Dateikopien.

## Ein Tool auswählen

| Anforderung | Empfohlenes Tool |
| --- | --- |
| Eine bekannte Datei untersuchen | `FileReadTool` |
| Dateien oder Text finden, wenn der Speicherort unbekannt ist | `FileSearchTool` |
| Eine Verzeichnisstruktur verstehen | `FolderReadTool` |
| Einen kleinen Teil einer bestehenden Datei ändern | `FilePatchTool` |
| Eine Datei erstellen oder vollständig ersetzen | `FileWriteTool` |
| Einen streng kontrollierten lokalen Befehl ausführen | `CommandLineTool` |
| Git-Änderungen und Historie untersuchen | `GitTool` |
| PHP-Syntax validieren | `DevLintPHPTool` |
| ExFace-Objektdaten lesen oder schreiben | `DataReadWriteTool`; `DataSheetReadTool` nur zum Lesen; `DataSheetImportTool` für konfigurierte Importschemas |
| Registrierte Modellobjekte lesen, erstellen oder aktualisieren | `ModelComponentReadWriteTool` |
| Zeilen registrierter Modellkomponenten importieren | `ModelComponentImportTool` |
| Das physische Schema einer SQL-Verbindung abrufen | `SqlDbmlTool` |
| Objektdaten anhand eines konfigurierten Attributs finden | `ModelObjectSearchTool` |
| Agentengedächtnis für den aktuellen Benutzer auflisten, speichern oder abrufen | `NotesListTool`, `NotesWriteTool`, `NotesSearchTool` oder `NotesReadTool` |
| Suchen, wo Modell-Elemente referenziert sind | `ModelSearchTool` |
| ExFace-Dokumentation lesen | `GetDocsTool` |
| Modell- oder UXON-Metadaten untersuchen | Eines der `Model*InfoTool`-Tools |
| Registrierte Komponententypen und ihre vollständigen Metadaten ermitteln | `ModelComponentSearchTool` |
| Kontextabhängige UXON-Eigenschaften und Werte finden | `UxonAutosuggestTool` |
| Erzeugtes UXON validieren | `UxonValidateTool` |
| Menü und Bildschirme einer App verstehen | `UiOverviewTool` |
| Eine konkrete Seiten- oder Widget-Instanz untersuchen | `UiWidgetInfoTool` |
| Deterministische Testausgaben bereitstellen | `MockTool` |

## Allgemeine Konfiguration

Jedes Tool wird unter `tools` in `CONFIG_UXON` konfiguriert. Der Objektschlüssel wird zu dem für das Modell sichtbaren Funktionsnamen. Wählen Sie einen kurzen, aktionsorientierten Namen, der das Ergebnis beschreibt, beispielsweise `ReadObjectData` oder `FindSourceFile`.

Eine Definition wählt ihren Prototyp über `alias` oder `class` aus und kann die erzeugten Werte für `name`, `description` und `arguments` überschreiben. Bevorzugen Sie einen Alias, da dieser unabhängig vom PHP-Namespace bleibt. Die Beschreibung sollte erläutern, wann das Modell das Tool aufrufen soll, statt lediglich seinen Namen zu wiederholen.

```json
{
  "tools": {
    "GetObject": {
      "alias": "axenox.GenAI.ModelObjectInfoTool",
      "description": "Find and describe a metaobject.",
      "arguments": [
        {
          "name": "search_term",
          "data_type": { "alias": "exface.Core.String" },
          "description": "Object UID, alias, or name"
        }
      ]
    }
  }
}
```

Werden `arguments` weggelassen, kommen die integrierten Argumentvorlagen zum Einsatz. Überschreiben Sie diese nur, wenn der Agent eine spezifischere Terminologie, Beispiele oder ein eingeschränktes Schema benötigt. Die Tool-Anweisungen sollten außerdem angeben, wann ein Aufruf verpflichtend ist, zum Beispiel: „Lesen Sie die Objektdefinition, bevor Sie UXON vorschlagen, das auf dessen Attribute verweist.“

### Gemeinsame Argumentbindung

Suchargumente, die Zahlen akzeptieren, suchen nach deren Textdarstellung. Übergeben Sie eine Zeichenkette, wenn die genaue Schreibweise wichtig ist, zum Beispiel `00123` oder `12.50`. Um ein Suchargument auf einen bestimmten Typ zu beschränken, konfigurieren Sie `data_type` oder geben Sie ein eigenes Schema unter `custom_properties.json_schema` an.

Jedes Tool stellt `normalizeArguments()` bereit, implementiert durch `AbstractAiTool`. Agenten-
und MCP-Aufrufe verwenden die Methode ueber den gemeinsamen Task-Handler; Concepts und
verschachtelte Tool-Aufrufe verwenden sie ebenfalls vor `invoke()`. Konkrete Tools erhalten
eine vollstaendige positionale Liste und ergaenzen keine eigenen Standardwerte.
Teilweise `arguments`-Anpassungen behalten die restlichen Prototyp-Parameter und deren Standardwerte.

- Benannte Argumente werden in konfigurierter Parameterreihenfolge gebunden, Listen nach Position.
- Nur ausgelassene Parameter erhalten ihren konfigurierten `default_value`, auch Pflichtparameter
  mit Standardwert. Standardwerte und uebergebene skalare Werte werden durch den Serviceparameter geparst.
- Ausgelassene optionale Parameter ohne Standardwert werden `null`. Explizites `null` bleibt bei
  optionalen Parametern erhalten und wird bei Pflichtparametern auch mit Standardwert abgewiesen.
- Fehlende Pflichtwerte, unbekannte Namen, ueberzaehlige Positionswerte und skalare Parsingfehler
  verhindern die Ausfuehrung vor Tool-Events oder Seiteneffekten.
- Strikte LLM-Schemas verlangen jeden Argumentschluessel; optionale Argumente akzeptieren jedoch
  auch JSON `null`. Pflichtargumente behalten ihr konfiguriertes Schema. Geparste boolesche Werte
  und Zahlen behalten ihren nativen Typ, statt in Zeichenketten umgewandelt zu werden.
- Strukturierte JSON-Objekte, Arrays und konfigurierte UXON-Standardwerte werden fuer UXON-verarbeitende Tools in verschachtelte
  PHP-Arrays umgewandelt. Originalargumente bleiben unveraendert; normalisierte Ausfuehrungsargumente
  werden separat gespeichert.

Standardwerte gehoeren in die Parametervorlagen, nicht in `invoke()`. Insbesondere deklarieren
`CommandLineTool` und `GitTool` den Wert `folder = "."`; `UxonAutosuggestTool` deklariert
`path = []` und `text = ""`. Tool-spezifische Berechtigungs- und semantische Pruefungen
verbleiben im konkreten Tool.

An das Modell zurückgesendete Tool-Ergebnisse kennzeichnen angehängte Fehler und Warnungen ausdrücklich. Diagnosen enthalten ihren Schweregrad und ihre Meldung sowie, sofern vorhanden, den Lösungshinweis aus dem Message-Modell der Exception. Wenn Fehler ein Ergebnis verhindert haben, weist die Antwort deutlich darauf hin, dass wegen der Fehler kein Ergebnis erzeugt wurde. Konversationsnachrichten und Tool-Call-Datensätze speichern dieses angereicherte Ergebnis, damit dieselben Diagnosen in der Konversationsoberfläche sichtbar sind; der rohe Wert bleibt im Ergebnisobjekt separat verfügbar. Bei kritischen Fehlern wird das Modell zusätzlich angewiesen, denselben Aufruf nicht unverändert zu wiederholen.

Tools mit eingebauten Textvergleichen koennen den Ablehnungstext ueber `security_failure_message`
anpassen (Standard: `This is not allowed`). Das aendert die Meldung, nicht die Zugriffsrechte.
Es gibt keine allgemeine konfigurierbare Eigenschaft `checks` oder `message`; verwenden Sie
die dokumentierten Grenzen des konkreten Prototyps.

## `CallActionTool`

**Alias:** `axenox.GenAI.CallActionTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CCallActionTool)

**Zweck.** Ruft eine vordefinierte ExFace-Aktion auf und liefert deren Daten oder Meldung.

**Verwenden, wenn.** Eine bekannte Plattformaktion die benoetigte Operation implementiert.
Konfigurieren Sie `action` mit deren UXON und optional `task` mit einem generischen Task-Modell.
Benannte Task-Werte stehen unter `task.parameters`, nicht unter `task.arguments`. Benannte
Tool-Argumente koennen als `[#argument_name#]`-Platzhalter in Aktions- und Task-Modellen
eingesetzt werden. Ohne `task` wird ein leerer generischer Task erzeugt.

**Ergebnis und Grenzen.** Datenergebnisse werden als JSON zurueckgegeben; andere Ergebnisse
verwenden die Aktionsmeldung. Stellen Sie nur eng begrenzte, fuer den Agenten geeignete
Aktionen bereit. Das Tool ist kein unbeschraenkter Aktionsselektor: Die Aktion wird in der
Konfiguration gewaehlt, nicht durch ein Tool-Aufrufargument.

## Dateizugriff konfigurieren

`CommandLineTool`, `GitTool`, `DevLintPHPTool`, `FileReadTool`, `FileWriteTool`, `FilePatchTool`, `FolderReadTool` und `FileSearchTool` verwenden gemeinsam die folgenden Eigenschaften:

| Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `base_path` | Vendor-Verzeichnis | Basisverzeichnis für relative Pfade. |
| `use_vendor_folder_as_base` | `true` | Verwendet standardmäßig das ExFace-Vendor-Verzeichnis als Basis; bei `false` wird das Basisverzeichnis der Workbench verwendet. Relative Werte für `base_path` werden unterhalb der ausgewählten Standardbasis aufgelöst. |
| `allowed_paths` | Innerhalb des Basispfads uneingeschränkt | Glob-ähnliche Positivliste für zugängliche Pfade. Verwenden Sie die engstmöglichen Pfade, die der Agent benötigt. |

Pfade werden vor dem Zugriff gegen die konfigurierte Basis und Positivliste validiert. Dadurch kann ein relativer Pfad den zulässigen Bereich nicht verlassen. Konfigurieren Sie für produktive Agenten immer `allowed_paths`. Gewähren Sie nur Zugriff auf den kleinsten Verzeichnisbaum, der die Aufgabe unterstützt; eng begrenzter Zugriff erhöht die Sicherheit und reduziert zugleich unnötige Festplattenzugriffe und Prompt-Inhalte.

## `CommandLineTool`

**Alias:** `axenox.GenAI.CommandLineTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CCommandLineTool)

**Zweck.** Führt einen Befehl in einem validierten Arbeitsverzeichnis aus und gibt die Konsolenausgabe als Markdown zurück.

**Verwenden, wenn.** Der Agent einen Diagnose-, Validierungs-, Test- oder Build-Befehl ausführen muss und kein spezialisiertes Tool denselben Vorgang bereitstellt. Typische Beispiele sind Syntaxprüfungen oder ein eng eingegrenzter Testbefehl.

**Nicht verwenden, wenn.** Stellen Sie keine universell einsetzbare Shell für routinemäßige Geschäftsprozesse, uneingeschränkte Dateisystemerkundung oder destruktive Administration bereit. Bevorzugen Sie ein spezialisiertes Tool, sobald der Vorgang einen stabilen Ein- und Ausgabevertrag besitzt.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `allowed_commands` | `[]` | Exakte Befehle oder reguläre Ausdrucksmuster, die ausgeführt werden dürfen. |
| `blocked_commands` | `[]` | Befehle oder Muster, die nicht ausgeführt werden dürfen. Eine Sperrregel hat Vorrang vor einer Freigaberegel. |
| `command_timeout` | `60` | Maximale Ausführungszeit in Sekunden. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `command` | Ja | Auszuführende Befehlszeile. |
| `folder` | Nein | Arbeitsverzeichnis relativ zum konfigurierten Basispfad. |

**Verwendung.** Konfigurieren Sie eine explizite Liste `allowed_commands`, eine defensive Liste `blocked_commands` und eng begrenzte Dateizugriffseinstellungen. Das Modell übergibt den vollständigen Befehl und optional ein Arbeitsverzeichnis. Sperrregeln haben Vorrang vor Freigaberegeln; eine leere Positivliste erlaubt ansonsten jeden nicht ausdrücklich gesperrten Befehl.

**Ergebnis und Grenzen.** Das Tool gibt die erfasste Konsolenausgabe in einem Markdown-Codeblock zurück. Ungültige Befehle, abgelehnte Verzeichnisse, Fehler und Zeitüberschreitungen führen zu einem Tool-Fehler. Begrenzen Sie die Ausführungszeit und verlassen Sie sich niemals darauf, dass das Modell entscheidet, ob ein uneingeschränkter Befehl sicher ist.

## `GitTool`

**Alias:** `axenox.GenAI.GitTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CGitTool)

**Zweck.** Führt vordefinierte Git-Operationen in einem validierten Repository-Verzeichnis aus. Die sicheren Standardeinstellungen erlauben einem Agenten, aktuelle Änderungen und die Commit-Historie zu untersuchen, ohne dateiverändernde Operationen freizuschalten.

**Verwenden, wenn.** Der Agent einen Arbeitsbaum validieren, Diffs untersuchen, frühere Arbeiten finden oder eine ältere Version einer Datei ansehen muss. Bevorzugen Sie dieses Tool für Git gegenüber dem `CommandLineTool`, da Designer Operationsnamen statt Befehlsregex konfigurieren.

**Nicht verwenden, wenn.** Aktivieren Sie verändernde Operationen nur, wenn der Agent sie ausdrücklich benötigt und sein Arbeitsablauf geeignete Prüfmechanismen enthält. Die Standardkonfiguration erlaubt weder Staging und Commits noch Branch-Wechsel, Netzwerksynchronisierung oder andere Repository-Änderungen.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `allowed_commands` | `["status", "diff", "log", "show", "blame", "grep"]` | Vordefinierte Namen von Git-Operationen. Zusätzlich unterstützte Leseoperationen sind `rev-list`, `rev-parse`, `ls-files`, `ls-tree`, `shortlog` und `describe`. Verändernde Operationen wie `stage`, `commit`, `switch`, `pull` und `push` müssen ausdrücklich aktiviert werden. Eine leere Liste sperrt alle Befehle. |
| `command_timeout` | `60` | Maximale Ausführungszeit in Sekunden. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `command` | Ja | Vollständiger Git-Befehl, der mit `git` und einer aktivierten Operation beginnt. |
| `folder` | Nein | Repository-Verzeichnis relativ zum konfigurierten Basispfad. |

**Verwendung.** Behalten Sie üblicherweise die standardmäßige Operationsliste bei und beschränken Sie `allowed_paths` auf die Repositorys, die der Agent untersuchen darf. Um eine weitere Operation freizugeben, fügen Sie ihren vordefinierten Namen zu `allowed_commands` hinzu; `stage` wird auf `git add` abgebildet. Unbekannte Namen werden als Konfigurationsfehler abgelehnt. Shell-Operatoren außerhalb von Argumenten in doppelten Anführungszeichen werden gesperrt, während Git-Suchmuster in Anführungszeichen Metazeichen wie Alternativen (`\|`) und Gruppierungen verwenden dürfen. Variablen- und Befehlssubstitutionen sowie Optionen, die Befehlsausgaben schreiben oder externe Diff- und Pager-Hilfsprogramme aufrufen, bleiben gesperrt.

**Ergebnis und Grenzen.** Das Tool gibt die Git-Ausgabe in einem Markdown-Codeblock zurück. Es wandelt die Git-Ausgabe nicht in strukturierte Daten um. Ausdrücklich aktivierte verändernde Befehle behalten ihr normales Git-Verhalten und sollten nur Agenten bereitgestellt werden, die Repository-Änderungen durchführen sollen.

## `DevLintPHPTool`

**Alias:** `axenox.GenAI.DevLintPHPTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CDevLintPHPTool)

**Zweck.** Validiert eine PHP-Datei mit dem eingebauten Lint-Modus der aktuellen PHP-Laufzeit, ohne die Datei auszuführen.

**Verwenden, wenn.** Ein autonomer Entwicklungsagent eine PHP-Datei erstellt oder verändert hat. Führen Sie das Tool aus, bevor die Änderung als abgeschlossen gilt, um Syntaxfehler schnell und lokal zu erkennen.

**Nicht verwenden, wenn.** PHP-Lint prüft ausschließlich die Syntax. Das Tool validiert weder Typen, Abhängigkeiten und Coding-Standards noch Tests oder Laufzeitverhalten und akzeptiert kein JavaScript oder andere Dateitypen.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | Pfad zu einer `.php`-Datei relativ zum konfigurierten Basispfad. |

**Verwendung.** Beschränken Sie `allowed_paths` auf die Quellbäume, die der Agent validieren darf. Das Tool legt das ausführbare Programm und die Lint-Option intern fest; das Modell kann nur einen validierten relativen Dateipfad übergeben und keine PHP- oder Shell-Optionen ergänzen.

**Ergebnis und Grenzen.** Das Tool gibt die PHP-Lint-Ausgabe in einem Markdown-Codeblock zurück. Ein Syntaxfehler ist ein normales Diagnoseergebnis, damit der Agent ihn beheben kann. Fehlende, nicht lesbare, abgelehnte und Nicht-PHP-Dateien erzeugen einen Tool-Fehler, ebenso ein Fehler beim Starten des PHP-Prozesses.

## `FileReadTool`

**Alias:** `axenox.GenAI.FileReadTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CFileReadTool)

**Zweck.** Liest eine bekannte Textdatei und gibt ihren Inhalt mit Dateimetadaten und sprachspezifischer Markdown-Formatierung zurück.

**Verwenden, wenn.** Der Agent bereits weiß, welche Quelldatei, Konfiguration oder welches Dokument die benötigten Details enthält. Dieses Tool ist die bevorzugte Wahl, um eine exakte Implementierung oder Konfiguration zu überprüfen, bevor eine Aussage getroffen oder eine Änderung vorgenommen wird.

**Nicht verwenden, wenn.** Ist der Pfad unbekannt, verwenden Sie zuerst `FileSearchTool` oder `FolderReadTool`. Lesen Sie keine vollständige große Datei, wenn ein relevanter Zeilenbereich ausreicht.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `include_instructions_for_github_copilot` | `true` | Hängt den Inhalt der für die angeforderte Datei geltenden Dateien `.github/instructions/*.instructions.md` an. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | Dateipfad relativ zum konfigurierten Basispfad. |
| `start_with_line` | Nein | Erste zurückzugebende Zeile bei einsbasierter Zeilennummerierung. |
| `max_lines` | Nein | Maximale Anzahl zurückzugebender Zeilen. |

**Verwendung.** Beschränken Sie die zugänglichen Pfade in der Tool-Konfiguration. Das Modell übergibt einen relativen `path` und kann mit `start_with_line` und `max_lines` seitenweise lesen. Lassen Sie `include_instructions_for_github_copilot` aktiviert, wenn einschlägige Repository-Anweisungen gemeinsam mit Quelldateien bereitgestellt werden sollen.

**Ergebnis und Grenzen.** Das Tool gibt den ausgewählten Inhalt als Markdown zurück. Fehlende, nicht lesbare oder nicht erlaubte Dateien führen zu einem Fehler. Die seitengestützte Ausgabe verhindert, dass große Dateien übermäßig viel Kontext belegen.

## `FileWriteTool`

**Alias:** `axenox.GenAI.FileWriteTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CFileWriteTool)

**Zweck.** Erstellt eine neue Datei oder ersetzt eine bestehende Datei innerhalb des zulässigen Pfadbereichs vollständig.

**Verwenden, wenn.** Der vollständige Zielinhalt bekannt ist, beispielsweise für ein neu erzeugtes Artefakt oder eine bewusst vollständig ersetzte kleine Datei.

**Nicht verwenden, wenn.** Verwenden Sie es nicht für eine kleine Änderung an einer bestehenden Datei, da unveränderter Inhalt verloren gehen kann. Nutzen Sie `FilePatchTool` für gezielte Änderungen.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | Zielpfad relativ zum konfigurierten Basispfad. |
| `content` | Ja | Vollständiger zu schreibender Inhalt. |

**Verwendung.** Konfigurieren Sie eine eng begrenzte Liste `allowed_paths`. Das Modell sendet den relativen Pfad und den vollständigen endgültigen Inhalt in einem Aufruf.

**Ergebnis und Grenzen.** Das Tool gibt eine einfache Statusmeldung zurück. Bestehender Inhalt wird überschrieben und nicht zusammengeführt; Schreibfehler oder Fehler bei der Pfadvalidierung führen zu einem Fehler.

## `FilePatchTool`

**Alias:** `axenox.GenAI.FilePatchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CFilePatchTool)

**Zweck.** Wendet einen oder mehrere exakte `SEARCH`/`REPLACE`-Blöcke auf eine Datei an, ohne nicht betroffene Inhalte neu zu schreiben.

**Verwenden, wenn.** Der Agent eine kleine, gut prüfbare Änderung an einer bestehenden Quell-, Konfigurations- oder Dokumentationsdatei vornehmen muss. Dies ist sicherer und effizienter, als die vollständige Datei mit `FileWriteTool` zu übertragen.

**Nicht verwenden, wenn.** Verwenden Sie es nicht, wenn der ursprüngliche Text unbekannt oder mehrdeutig ist. Lesen Sie zuerst den relevanten Dateiinhalt, damit der Suchblock exakt übereinstimmen kann.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | Zielpfad relativ zum konfigurierten Basispfad. |
| `patch` | Ja | Patch mit exakten Such- und Ersetzungsblöcken. |

```text
exact text, including whitespace
replacement text
```

**Verwendung.** Das Modell übergibt einen relativen Pfad und einen oder mehrere Patch-Blöcke. Beim Suchtext wird zwischen Groß- und Kleinschreibung unterschieden und Leerraum exakt berücksichtigt. Daher sollte jeder Block aus der aktuellen Datei kopiert, klein genug für eine einfache Prüfung und zugleich eindeutig genug zur Identifikation genau einer Stelle sein. Ein leerer Suchabschnitt kann eine Datei erstellen oder Inhalt anhängen.

**Ergebnis und Grenzen.** Die Blöcke werden der Reihe nach angewendet, wobei jeweils nur das erste Vorkommen des Suchtexts ersetzt wird. Fehlerhaft formatierte Blöcke und nicht gefundener Suchtext führen zu einem Fehler, statt eine Position zu erraten.

## `FolderReadTool`

**Alias:** `axenox.GenAI.FolderReadTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CFolderReadTool)

**Zweck.** Listet ein Verzeichnis als verschachtelten Markdown-Baum auf.

**Verwenden, wenn.** Der Agent einen schnellen strukturellen Überblick benötigt, bevor er zu lesende Dateien auswählt, beispielsweise beim Einstieg in eine unbekannte App oder bei der Suche nach einem wahrscheinlichen Implementierungsbereich.

**Nicht verwenden, wenn.** Listen Sie kein großes Paket rekursiv auf, nur um einen Dateinamen oder ein Textvorkommen zu finden. Für eine konkrete Suche ist `FileSearchTool` effizienter.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `depth` | `0` | Maximale Rekursionstiefe; `0` bedeutet unbegrenzt. |
| `exclude_dot_paths` | `true` | Lässt Dateien und Verzeichnisse aus, deren Namen mit einem Punkt beginnen. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | Verzeichnis relativ zum konfigurierten Basispfad. |

**Verwendung.** Konfigurieren Sie einen eng begrenzten Basispfad und setzen Sie für große Verzeichnisbäume eine endliche `depth`. Das Modell übergibt den relativen Verzeichnispfad.

**Ergebnis und Grenzen.** Das Ergebnis ist eine verschachtelte Markdown-Liste. Eine unbegrenzte Tiefe kann große Antworten und unnötige Festplattenzugriffe verursachen; Punktpfade werden standardmäßig ausgelassen.

## `FileSearchTool`

**Alias:** `axenox.GenAI.FileSearchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CFileSearchTool)

**Zweck.** Findet Dateien anhand eines Verzeichnismusters und Dateinamens sowie optional anhand einer Textsuche oder eines regulären Ausdrucks innerhalb passender Dateien.

**Verwenden, wenn.** Der Agent weiß, wonach er sucht, aber nicht, in welcher Datei es sich befindet. Das Tool eignet sich, um eine Klasse, einen Konfigurationsschlüssel, einen Methodenaufruf oder eine Formulierung in der Dokumentation zu finden, bevor die relevanten Dateien gelesen werden.

**Nicht verwenden, wenn.** Ist die genaue Datei bereits bekannt, rufen Sie direkt `FileReadTool` auf. Vermeiden Sie breit angelegte rekursive Suchen als Ersatz für einen klaren Suchbegriff.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `include_extract_line` | `true` | Nimmt bei einer Inhaltssuche Auszüge der passenden Zeilen in das Ergebnis auf. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | Zu durchsuchendes Verzeichnis oder Verzeichnismuster. |
| `name` | Nein | Glob-Muster für Dateinamen; standardmäßig alle Dateien. |
| `query` | Nein | Text, Zahl oder regulärer Ausdruck für die Suche in Dateiinhalten. |

**Verwendung.** Das Modell übergibt ein Verzeichnismuster, optional ein Glob-Muster für Dateinamen und optional eine Inhaltssuche. Ein einzelnes `*` entspricht einem Pfadsegment, während `**` mehrere Ebenen umfassen kann. Ohne `**` werden nur Dateien direkt in den passenden Verzeichnissen durchsucht, nicht deren Unterverzeichnisse. Mit dem standardmäßigen Vendor-Basisverzeichnis durchsucht `*` Dateien direkt in Vendor-Verzeichnissen der ersten Ebene, während `exface/core/Docs/**` die Core-Dokumentation rekursiv durchsucht. Mit `include_extract_line` legen Sie fest, ob passende Zeilen ausgegeben werden.

**Ergebnis und Grenzen.** Das Ergebnis listet passende Pfade und bei Bedarf Auszüge passender Zeilen auf. Vermeiden Sie eine unbegrenzte `**`-Suche ab dem Vendor-Stammverzeichnis. Engere Pfade reduzieren Ausführungszeit, Festplattenzugriffe und Antwortgröße.

**Beispielausgabe.** Eine Suche mit `path="exface/core/Docs/**"`, `name="*.md"` und `query="JsonEditor.md"` kann Folgendes enthalten:

```markdown
- `exface/core/Docs/developer_docs/Facades/Common_JS_libraries/index.md`
> L4: - [JSON and UXON editing with JSONEditor](JsonEditor.md)
```

Das vollständige Ergebnis beginnt mit einer Zusammenfassung der Suche. Auszüge enthalten die Zeilennummern der Quelldatei und entfallen, wenn `include_extract_line` auf `false` gesetzt ist oder keine Inhaltssuche angegeben wurde. Ohne Treffer lautet das Ergebnis `- No matches found.`.

## `SqlDbmlTool`

**Alias:** `axenox.GenAI.SqlDbmlTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CSqlDbmlTool)

**Zweck.** Erzeugt ein physisches DBML-Schema aus den tabellenartigen ExFace-Metaobjekten, die einer SQL-Datenverbindung zugeordnet sind.

**Verwenden, wenn.** Ein Agent Tabellennamen, Spaltennamen, Datentypen, Enum-Werte und Beziehungen einer Verbindung nur bei Bedarf benötigt. Dadurch muss ein möglicherweise großes Schema nicht über `SqlDbmlConcept` in jeden Prompt eingefügt werden.

**Nicht verwenden, wenn.** Verwenden Sie es nicht für Nicht-SQL-Verbindungen, auf benutzerdefinierten SQL-Anweisungen basierende Objekte oder ausführbare DDL. Nutzen Sie `MetamodelDbmlConcept`, wenn konzeptionelle Metaobjektnamen in jedem Prompt benötigt werden.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `connection` | Ja | UID oder namespaced Alias der SQL-Datenverbindung. |
| `data_address_search` | Nein | Text oder Zahl für die Suche in Metaobjekt-Datenadressen, ohne Beachtung der Groß-/Kleinschreibung. |

**Verwendung.** Übergeben Sie UID oder Alias der konfigurierten Verbindung. Lassen Sie `data_address_search` weg, um alle tabellenartigen Objekte der Verbindung abzurufen. Um ein großes Schema einzuschränken, übergeben Sie Text, der in den physischen Tabellenadressen enthalten ist: Beispielsweise wählt `dbo.` Objekte im Schema `dbo` aus und `order_` Objekte, deren Adressen dieses Tabellennamenfragment enthalten.

**Ergebnis und Grenzen.** Das Ergebnis ist DBML mit vorangestellter erkannter SQL-Engine. Beziehungen werden nur ausgegeben, wenn beide Objekte im Ergebnis enthalten sind. Fehlende Verbindungen, Nicht-SQL-Verbindungen und Auswahlen ohne passende Tabellenobjekte erzeugen einen Tool-Fehler. Das Tool liest das ExFace-Metamodell und untersucht nicht das Live-Datenbankschema.

## `DataSheetReadTool`

**Alias:** `axenox.GenAI.DataSheetReadTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CDataSheetReadTool)

**Zweck.** Liest ExFace-Objektdaten mithilfe einer DataSheet-UXON-Abfrage.

**Verwenden, wenn.** Der Agent aktuelle Geschäfts- oder Modelldaten benötigt und das Zielobjekt sowie die relevanten Attribute bereits kennt. Die Abfrage kann Spalten auswählen, Zeilen filtern, Ergebnisse sortieren oder aggregieren und große Ergebnismengen seitenweise abrufen.

**Nicht verwenden, wenn.** Erraten Sie keine Objekt- oder Attributaliasse. Ermitteln und überprüfen Sie diese zuerst mit `ModelObjectInfoTool`. Fordern Sie keine vollständigen Objekte oder unbegrenzten Zeilenmengen an, wenn nur wenige Felder oder Datensätze benötigt werden.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `data_sheet` | Ja | DataSheet-UXON-Objekt, das die Abfrage beschreibt. |

```json
{
  "object_alias": "exface.Core.OBJECT",
  "columns": [
    { "expression": "ALIAS" },
    { "expression": "NAME" }
  ],
  "filters": {
    "operator": "AND",
    "conditions": [
      { "expression": "ALIAS", "comparator": "=", "value": "USER" }
    ],
    "nested_groups": []
  },
  "sorters": null,
  "aggregators": null,
  "rows_limit": 25,
  "rows_offset": 0
}
```

**Verwendung.** Übergeben Sie das obige Objekt als Argument `data_sheet`, nicht als JSON-kodierten String. Strikte Tool-Schemas verlangen alle sieben gezeigten Eigenschaften. Verwenden Sie `null` für ungenutzte `filters`, `sorters`, `aggregators` und `rows_limit`; das Tool entfernt diese Null-Eigenschaften vor dem Erstellen des DataSheets und behandelt sie wie ausgelassene Eigenschaften. Ein Zeilenlimit mit `null` oder ohne Angabe verwendet den Tool-Standardwert 100 und bedeutet keine unbegrenzte Abfrage. `rows_offset` ist eine nicht negative Ganzzahl, hat den Standardwert `0` und akzeptiert kein `null`. Explizite leere Arrays und Bedingungsgruppen bleiben möglich. Spalten verwenden `expression` und Bedingungswerte sind Strings. Die Anweisungen des Agenten sollten für Objekte, die viele Datensätze enthalten können, ein angemessenes Zeilenlimit vorschreiben.

**Laufzeitregeln.** Spaltenausdrücke und Ausdrücke in Filterbedingungen, auch in verschachtelten Gruppen, MÜSSEN gültige Attributaliasse des ausgewählten Objekts einschließlich gültiger Relationspfade verwenden. Prüfen Sie die Aliasse anhand der Objektmetadaten; erraten Sie sie nicht und verwenden Sie keine Anzeigetexte oder direktes SQL. Das Argumentschema stellt die erlaubten Vergleichsoperatoren als Enum bereit; die Beschreibung nennt jedes Symbol mit seinem symbolischen Namen aus `ComparatorDataType`, zum Beispiel `== (EQUALS)` und `[ (IN)`. Die Regeln erklären außerdem, dass `=` bei Strings ohne Beachtung der Groß-/Kleinschreibung auf enthaltenen Text prüft, `==` exakte Gleichheit bedeutet und `[` für IN statt für enthaltenen Text steht. Die Regeln verlangen nur benötigte Spalten und Zeilen und nennen das Standardlimit 100 sowie die Obergrenze 1.000 für explizite Limits.

**Ergebnis und Grenzen.** Das Ergebnis enthält standardmäßig eine Markdown-Tabelle; die weiteren Ausgabemodi sind unten beschrieben. Es gelten die üblichen ExFace-Objektberechtigungen und DataSheet-Lesebeschränkungen. Ungültige Objektaliasse, Ausdrücke oder Filter führen zu Fehlern.

**Systemspalten.** Nicht aggregierte Lesevorgänge fordern automatisch die Systemattribute des Objekts an, einschließlich konfigurierter Nebenläufigkeitszeitstempel und Systemkennungen, auch wenn das LLM nur fachliche Spalten auswählt. Diese Felder erscheinen in der Ausgabe; die Laufzeitregeln verlangen, ursprüngliche Nebenläufigkeitswerte für spätere Aktualisierungen beizubehalten. Für gruppierte oder vollständig aggregierte Abfragen fordert das Tool keine zusätzlichen Systemspalten an, damit die Aggregationssemantik erhalten bleibt.

**Konfiguration.** Das Tool stellt UXON-Eigenschaften zur Steuerung von Objektzugriff, Format und Kontext bereit:

| UXON-Eigenschaft | Typ | Standard | Beschreibung |
| --- | --- | --- | --- |
| `allowed_objects` | array | `[]` | Beschränkt das Hauptobjekt der Abfrage auf vollqualifizierte Aliasse (ohne Beachtung der Groß-/Kleinschreibung) oder reguläre Ausdrücke mit Begrenzungszeichen, z. B. `["exface.Core.PAGE", "/^exface\\.Core\\./"]`. Regex-Flags steuern die Groß-/Kleinschreibung. Ohne Angabe oder bei leerem Array sind alle für den aktuellen Benutzer zugänglichen Objekte erlaubt. Ungültige oder leere Einträge erzeugen Konfigurationsfehler. |
| `output_mode` | enum | `markdown_table` | Einer von `markdown_table`, `markdown` oder `json`. |
| `header_level` | integer | `2` | Markdown-Überschriftenebene für die Abschnittsüberschriften, zulässiger Bereich 1-6. Ungültige Werte erzeugen eine Warnung und fallen auf `2` zurück. |
| `include_object_description` | boolean | `true` bei `markdown_table`, sonst `false` | Fügt nach den Daten einen kurzen Objektbeschreibungsblock hinzu, sofern verfügbar. |

Die Liste wird vor dem Lesen gegen den Alias des aufgelösten Hauptobjekts geprüft, auch bei einem vorbereiteten DataSheet oder einer Objekt-UID. Sie beschränkt keine verbundenen Objekte in Attribut-Relationspfaden; die normalen DataSheet-Berechtigungen gelten weiterhin. Konfigurierte Muster werden in den Laufzeitregeln aufgeführt.

**Ausgabemodi.** Das Tool unterstützt drei Renderings: `markdown_table` (Standard), `markdown` und `json`. `markdown_table` eignet sich am besten für Mehrzeilergebnisse. `markdown` wechselt auf eine Datensatz-für-Datensatz-Zusammenfassung für leere, einzeilige oder breite Ergebnisse, wenn eine kompakte Tabelle keine klare Darstellung mehr ist.

**Rückgabewert.** Das Tool liefert einen String, der durch `renderOutput()` erzeugt wird. Die Ausgabe beginnt immer mit einem kurzen Satz wie `Read data of object ...`, gefolgt vom gewählten Payload (`markdown_table`, `markdown` oder `json`) und optional einem Objektbeschreibungsblock, wenn das aktiviert ist.

**Warnungen und behebbare Fehler.** Nicht unterstützte oder ungültige Konfigurationen werden als Warnungen behandelt, nicht als harte Fehler. Das Tool fällt auf den sicheren Standardwert zurück und setzt die Antwort fort. Leere Ergebnismengen erzeugen ebenfalls eine Warnung; das Rendern der Objektbeschreibung wird bei Fehlern abgefangen und als Warnung geloggt, ohne das Tool-Ergebnis zu brechen.

## `DataReadWriteTool`

**Alias:** `axenox.GenAI.DataReadWriteTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CDataReadWriteTool)

**Zweck.** Liest, erstellt oder aktualisiert Daten mit gemeinsamen Objekt- und Operationsbeschränkungen. Schreibdaten verwenden kompakte, objektunabhängige DataSheets ohne separate Importschemas je Objekt.

**Verwenden, wenn.** Der Agent Lese- und/oder Schreibzugriff auf ausdrücklich erlaubte Objekte benötigt. Jede aktivierte Operation gilt für jedes erlaubte Objekt; verwenden Sie separate Instanzen, wenn Lese- und Schreibziele unterschiedlich sind.

**Nicht verwenden, wenn.** Erraten Sie keine Aliasse und erlauben Sie keine uneingeschränkten Schreibzugriffe. Prüfen Sie Metadaten zuerst mit `ModelObjectInfoTool`. Für verschachtelte Sheets oder feldspezifische Importschemas verwenden Sie `DataSheetImportTool`; zum Lesen verwenden Sie `DataSheetReadTool`.

| UXON-Eigenschaft | Typ | Erforderlich | Beschreibung |
| --- | --- | --- | --- |
| `allowed_objects` | array | Ja | Nicht leere Liste vollqualifizierter Objektaliasse oder regulärer Ausdrücke mit Begrenzungszeichen. Einfache Aliasse beachten keine Groß-/Kleinschreibung; Regex-Flags steuern diese. Fehlende, leere oder ungültige Konfiguration ist ein Fehler: Standardmäßig ist kein Objekt zugänglich. |
| `allowed_operations` | Enum-Array | Ja | Nicht leere Teilmenge aus `read`, `create`, `update`. Fehlende, leere oder ungültige Konfiguration ist ein Fehler. Nur konfigurierte Operationen und ihre DataSheet-Formate werden angeboten; deaktivierte Operationen werden zur Laufzeit abgelehnt. Kein Löschen oder Upsert. |

```json
{
  "alias": "axenox.GenAI.DataReadWriteTool",
  "name": "manage_products",
  "allowed_objects": ["my.App.PRODUCT"],
  "allowed_operations": ["read", "create", "update"]
}
```

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `operation` | Ja | Eine der konfigurierten Operationen `read`, `create`, `update`. |
| `data_sheet` | Ja | DataSheet-Leseabfrage oder Schreibobjekt mit `object_alias`, `columns` und positionsbasierten `rows`. |

Die Argumentreihenfolge ist zuerst `operation`, dann `data_sheet`, damit Logs die Operation vor den Nutzdaten anzeigen.

**Beispiel zum Lesen.**

```json
{
  "operation": "read",
  "data_sheet": {
    "object_alias": "my.App.PRODUCT",
    "columns": [{"expression": "UID"}, {"expression": "NAME"}],
    "filters": null,
    "sorters": null,
    "aggregators": null,
    "rows_limit": 25,
    "rows_offset": 0
  }
}
```

**Lesen.** Unterstützt Filter, Sortierungen, Aggregatoren, Pagination, Standardlimit 100 und Obergrenze 1.000 für explizite Limits. Strikte Schemas verlangen alle gezeigten Abfrageeigenschaften; verwenden Sie null für ungenutzte nullable Optionen und `0` für den initialen Offset. Leseabfragen akzeptieren keine Zeilen. Verbundene Attribute sind beim Lesen unter normalen DataSheet-Berechtigungen erlaubt; die Liste beschränkt das aufgelöste Hauptobjekt.

**Ausgabeformat.** Dieses Tool erweitert direkt `AbstractAiTool`, nicht `DataSheetReadTool`. Es liefert immer DataSheet-JSON ohne einleitenden Text, Markdown-Rendering oder Objektbeschreibungen. Die bisherigen Einstellungen `output_mode`, `header_level` und `include_object_description` werden nicht unterstützt. Verwenden Sie `DataSheetReadTool`, wenn konfigurierbares Lese-Rendering benötigt wird. Beide Tools teilen Abfrageschemas, Eingabevorbereitung und Leseregeln über `DataSheetReadRules`. Leere Leseergebnisse enthalten eine separate Warnung.

**Systemspalten.** Wie bei `DataSheetReadTool` fordern nicht aggregierte Lesevorgänge automatisch Systemattribute an und geben ihre Werte zurück. So sieht der Agent Kennungen und Nebenläufigkeitszeitstempel, ohne deren Aliasse vorher kennen zu müssen. Die Laufzeitregeln erläutern dies und verlangen, ursprüngliche Werte für Aktualisierungen beizubehalten. Gruppierte und vollständig aggregierte Abfragen fordern keine zusätzlichen Systemspalten an.

**Beispiel zum Erstellen.**

```json
{
  "operation": "create",
  "data_sheet": {
    "object_alias": "my.App.PRODUCT",
    "columns": [
      {"expression": "NAME"},
      {"expression": "PRICE"}
    ],
    "rows": [
      ["New product", 19.5]
    ]
  }
}
```

**Beispiel zum Aktualisieren.**

```json
{
  "operation": "update",
  "data_sheet": {
    "object_alias": "my.App.PRODUCT",
    "columns": [
      {"expression": "UID"},
      {"expression": "NAME"},
      {"expression": "PRICE"}
    ],
    "rows": [
      ["123", "Updated product", 24.5]
    ]
  }
}
```

**Verwendung.** Jede Zeile muss genau einen Wert je Spalte in Spaltenreihenfolge enthalten. Werte können Strings, Zahlen, boolesche Werte oder `null` sein. Null fordert einen leeren Wert an; lassen Sie Spalten weg, die unverändert bleiben sollen. Aktualisierungen lehnen Null- oder Leerwerte für Pflichtattribute ab, statt sie stillschweigend zu ignorieren. Standardwerte beim Erstellen, feste Werte und Behaviors können übergebene Werte gemäß den normalen DataSheet-Regeln ersetzen. `columns` und `rows` müssen beide nicht leer sein. Doppelte Ausdrücke, Zeilenobjekte mit benannten Feldern, zusätzliche DataSheet-Optionen und verschachtelte Zellwerte werden abgelehnt. Das Tool wandelt positionsbasierte Zeilen in normale UXON-Zeilenobjekte um und verwendet den regulären DataSheet-Import.

**Laufzeitregeln und Grenzen.** Das aufgelöste Objekt muss vor dem Schreiben zu `allowed_objects` passen. Nur direkte schreibbare Attribute (und die UID zur Zeilenidentifikation) werden unterstützt; Relationspfade, Formeln, Konstanten, aggregierte Spalten, verschachtelte Sheets und filterbasierte Aktualisierungen werden abgelehnt. Schreiben Sie verbundene Objekte durch separate Aufrufe für ausdrücklich erlaubte Ziele. Aktualisierungen verlangen die UID-Spalte des Objekts und eine einzelne, nicht leere UID in jeder Zeile; UID-Listen mit dem konfigurierten Trennzeichen des Attributs werden abgelehnt. Das Tool ruft `dataCreate(false)` oder `dataUpdate(false)` auf: Erstellen aktualisiert keine vorhandenen Datensätze und Aktualisieren erstellt keine fehlenden Datensätze. Reguläre DataSheet-Validierung, Transaktionen und Behaviors bleiben aktiv. Es gibt keine Pagination oder Zeilenobergrenze wie beim Lesen.

**Ergebnis.** Jede Operation liefert den regulären JSON-Export des resultierenden DataSheets mit `object_alias`, Spaltendefinitionen, Zeilenobjekten mit benannten Feldern (statt positionsbasierter Eingabezeilen) und Abfrageoptionen. Erstellen und Aktualisieren liefern das gespeicherte Sheet einschließlich darin verfügbarer generierter Werte, nicht eine Meldung mit der Anzahl betroffener Zeilen. Reguläre Exporte lassen `rows` bei leeren Sheets weg. Hinweise und Warnungen bleiben vom JSON-Wert getrennt. Ungültige Eingaben, nicht erlaubte Operationen oder fehlgeschlagene Datenzugriffe erzeugen Tool-Fehler.

**Konfliktprüfung beim Aktualisieren.** Bei aktivierten Aktualisierungen hängen nicht aggregierte Lesevorgänge objektspezifische Aktualisierungsanforderungen aus `DataSheetWriteRules` im Ergebnisanhang an, getrennt vom JSON-Wert. Aktivierte Timestamping-Behaviors mit Konfliktprüfung verlangen ihr konfiguriertes Änderungszeit-Attribut (nicht zwingend `MODIFIED_ON`); deaktivierte Behaviors oder Konfliktprüfungen fügen keine Anforderungen hinzu. Lesen Sie jede Zielzeile einschließlich UID und Nebenläufigkeitsfeldern und geben Sie die ursprünglichen Zeitstempel unverändert in den positionsbasierten Aktualisierungszeilen zurück, auch bei schreibgeschützten Feldern. Fehlende Spalten erzeugen vor dem Schreiben einen Fehler mit Korrekturhinweis. Erfinden Sie keine Zeitstempel, verwenden Sie nicht die aktuelle Zeit und laden Sie unmittelbar vor dem Speichern keine neuen Zeitstempel, um die Konfliktprüfung zu umgehen. Lesen und prüfen Sie bei einem Konflikt die geplanten Änderungen erneut. Beim Erstellen ist kein vorheriger Zeitstempel erforderlich. Reine Leseinstanzen sowie gruppierte oder vollständig aggregierte Ergebnisse enthalten keine Schreibanforderungen; `ModelObjectInfoTool` bleibt auf Objektmetadaten beschränkt.

## `ModelObjectSearchTool`

**Alias:** `axenox.GenAI.ModelObjectSearchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelObjectSearchTool)

**Zweck.** Durchsucht das in `data_sheet` konfigurierte Objekt anhand der ersten konfigurierten Spalte. Standardmäßig wird `exface.Core.OBJECT` anhand von `NAME` durchsucht.

**Verwenden, wenn.** Der Agent eine kompakte Liste von Zeilen benötigt, die zu einem vom Benutzer vorgegebenen Wert in einem festgelegten Attribut passen.

**Nicht verwenden, wenn.** Verwenden Sie es nicht für erweiterte Modellanalyse oder Alias-/UID-Suche über viele Kriterien. Nutzen Sie `ModelObjectInfoTool` oder `DataSheetReadTool` für umfassendere Abfragen.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `data_sheet` | `exface.Core.OBJECT` mit `NAME` als erster Spalte | Vollständige DataSheet-UXON für das durchsuchte Objekt und die zurückgegebenen Attribute. Die erste Spalte ist das Suchattribut. Sie kann außerdem zusätzliche Filter, Sortierungen und ein Zeilenlimit enthalten. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `object_name` | Ja | Text oder Zahl für einen exakten Vergleich mit der ersten konfigurierten DataSheet-Spalte. |

**Standard-Suchkonfiguration.** Die erste konfigurierte Spalte wird immer als Suchattribut verwendet und ebenfalls im Ergebnis zurückgegeben. Das Standardobjekt ist `exface.Core.OBJECT`; seine erste Spalte und sein Suchattribut ist `NAME`. Die weiteren standardmäßig zurückgegebenen Attribute sind `UID`, `ALIAS`, `ALIAS_WITH_NS`, `LABEL`, `SHORT_DESCRIPTION`, `APP`, `READABLE_FLAG`, `WRITABLE_FLAG`, `DATA_SOURCE`, `PARENT_OBJECT`, `HAS_DEFAULT_EDITOR` und `INHERIT_DATA_SOURCE_BASE_OBJECT`.

**Verwendung.** Setzen Sie das zu durchsuchende Attribut an die erste Stelle in `data_sheet.columns`, gefolgt von allen weiteren zurückzugebenden Attributen. Übergeben Sie seinen Suchwert in `object_name`. Eine DataSheet für `axenox.GenAI.AI_AGENT`, die mit `NAME` beginnt, sucht beispielsweise Agenten nach Namen; beginnt sie mit `UID`, sucht sie nach UID. In der DataSheet konfigurierte Filter werden zusätzlich zu diesem erzeugten Suchfilter angewendet. Lesevorgänge sind auf 100 Zeilen begrenzt. `ToolIntroductionConcept` listet für jede konfigurierte Instanz das effektive Suchobjekt, das Suchattribut der ersten Spalte und die zurückgegebenen Attribute oder Ausdrücke auf.

**Ergebnis und Grenzen.** Das Tool gibt die konfigurierten DataSheet-Spalten als Markdown-Tabelle zurück. Die verfügbaren Spalten hängen vom Metamodell des konfigurierten Objekts ab. Leere Treffer werden als Warnhinweis zurückgegeben.

## `DataSheetImportTool`

**Alias:** `axenox.GenAI.DataSheetImportTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CDataSheetImportTool)

**Zweck.** Validiert und speichert eine oder mehrere DataSheet-Nutzlasten in explizit konfigurierten ExFace-Objekten.

**Verwenden, wenn.** Der Agent strukturierte Geschäftsdaten erstellen oder aktualisieren muss und die zulässigen Ziele und Felder vorab definiert werden können. Das Tool eignet sich für begrenzte Workflows, beispielsweise um ein geprüftes Ergebnis zu erfassen oder einen Datensatz eines bekannten Typs zu erstellen.

**Nicht verwenden, wenn.** Stellen Sie keinen uneingeschränkten Schreibzugriff bereit und erlauben Sie dem Modell nicht, beliebige Objekte und Attribute auszuwählen. Verwenden Sie ein Lese-Tool, wenn keine dauerhafte Änderung erforderlich ist.

| UXON-Eigenschaft | Beschreibung |
| --- | --- |
| `save_as` | Definiert ein zulässiges Ziel-DataSheet-Schema. |
| `data_schemas` | Definiert mehrere zulässige Zielschemata. Jedes Schema kann ein Objekt, Spalten und Sub-Sheets angeben. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `data_sheet` | Ja | Ein DataSheet-UXON-Objekt oder ein Array aus DataSheet-Objekten. |

**Verwendung.** Konfigurieren Sie entweder `save_as` für ein einzelnes Zielschema oder `data_schemas` für mehrere zulässige Schemata. Beschränken Sie jedes Schema auf genau die Objekte, Spalten und Sub-Sheets, die der Agent ändern darf. Das Modell übergibt anschließend ein passendes DataSheet-Objekt oder ein Array von Objekten.

**Ergebnis und Grenzen.** Das Tool verwendet den regulären DataSheet-Speichervorgang und gibt die Anzahl importierter Zeilen zurück. ExFace-Autorisierung und -Validierung bleiben aktiv. Ungültige Zeilen werden, sofern die Verarbeitung fortgesetzt werden kann, als Exceptions gemeldet; kritische Fehler brechen den Import ab.

## `NotesListTool`

**Alias:** `axenox.GenAI.NotesListTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CNotesListTool)

**Zweck.** Listet Typen und Themen aktueller langfristiger Notizen für den aufrufenden Agenten und den authentifizierten Benutzer auf, ohne deren Inhalte offenzulegen.

**Verwenden, wenn.** Der Agent einen kompakten Überblick über seine verfügbaren Notizen benötigt, beispielsweise als Prompt-Kontext vor der Entscheidung über eine gezielte Suche.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `max_results` | Nein | Maximale Anzahl zurückgegebener Notizen, absteigend nach Änderungszeitpunkt sortiert. Der Standardwert ist `20`; der Wert muss eine positive Ganzzahl sein. |

**Ergebnis und Grenzen.** Gibt eine durch `max_results` begrenzte Markdown-Tabelle mit den Spalten `Type` und `Topic` zurück, absteigend nach Änderungszeitpunkt sortiert. Benutzer- und Agentenfilter werden immer aus der aktuellen Anfrage abgeleitet und können nicht vom Modell übergeben werden. Notiztexte und UIDs werden weder gelesen noch zurückgegeben.

## `ModelComponentReadWriteTool`

**Alias:** `axenox.GenAI.ModelComponentReadWriteTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelComponentReadWriteTool)

**Zweck.** Spezialisiert `DataReadWriteTool` auf alle Objekte in `model.objects` der installierten globalen `config/ComponentRegistry.config.json`.

**Verwenden, wenn.** Ein Agent registrierte Modellkomponenten untersuchen oder bearbeiten soll, ohne eine separate Objektfreigabe zu pflegen. Vor dem Schreiben die Objektmetadaten prüfen.

**Nicht verwenden, wenn.** Für eine eigene Objektauswahl oder Geschäftsdaten außerhalb der Registry `DataReadWriteTool` verwenden. Löschen, Upsert, verschachteltes Schreiben und Schreiben über Relationspfade werden nicht unterstützt.

```json
{
  "alias": "axenox.GenAI.ModelComponentReadWriteTool",
  "allowed_operations": ["read", "create", "update"]
}
```

**Konfiguration.** `allowed_operations` ist erforderlich und enthält eine nicht leere Auswahl aus `read`, `create`, `update`. `allowed_objects` nicht konfigurieren: Die Auswahl kommt aus der Registry; Überschreibungsversuche führen zu einem Fehler. Ohne Modellobjekte wird kein Zugriff gewährt. Beschreibungen erklären den Speicherort der Konfiguration; Schreibbarkeit und normale Berechtigungen gelten weiterhin.

**Argumente und Ergebnis.** Wie bei [DataReadWriteTool](#datareadwritetool): zuerst `operation`, dann `data_sheet`; Abfragen zum Lesen, positionale Skalar-/Null-Zeilen zum Schreiben und Standard-DataSheet-JSON als Ergebnis. Alle dortigen Grenzen und Prüfungen gelten, einschließlich Lesepaginierung, separater Schreibvorgänge für verknüpfte Objekte, Updates per UID und unveränderter Übernahme der ursprünglichen Zeitstempel aus vorherigen Lesevorgängen. Schreibgeschützte Prototypkataloge bleiben schreibgeschützt.

## `ModelComponentImportTool`

**Alias:** `axenox.GenAI.ModelComponentImportTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelComponentImportTool)

**Zweck.** Importiert Konfigurationszeilen in schreibbare Objekte aus `model.objects` der installierten Komponenten-Registry.

**Verwenden, wenn.** Modellkonfiguration mit benannten Zeilenfeldern und normaler DataSheet-Speicherlogik importiert werden soll.

**Nicht verwenden, wenn.** Für geprüfte Änderungen mit Konflikterkennung seit einem früheren Lesevorgang `ModelComponentReadWriteTool` verwenden. Dieses Importtool lädt aktuelle Sperrzeitstempel vor dem Speichern neu. Es liest oder löscht keine Nutzdaten.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `data_sheet` | Ja | Ein Objekt oder eine nicht leere Liste von Objekten, jeweils nur mit `object_alias` und nicht leeren, benannten `rows`. |

Formbeispiel (Zeilenausschnitt; strikte KI-Aufrufe enthalten jedes angebotene Objektfeld):

```json
{
  "data_sheet": {
    "object_alias": "exface.Core.OBJECT",
    "rows": [{"UID": "existing-object-uid", "NAME": "Updated object name"}]
  }
}
```

**Schema und Sicherheit.** Keine objektspezifische Konfiguration ist nötig. Schemas bieten alle direkten schreibbaren Attribute einschließlich ausgeblendeter Felder sowie die UID für vorhandene Zeilen an. Schreibgeschützte Objekte und Attribute werden ausgeschlossen. Strikte KI-Schemas verlangen jedes Zeilenfeld und erlauben Nullwerte. Null behält die normale DataSheet-Leerwertsemantik und bedeutet nicht „unverändert lassen“. Für Teiländerungen bevorzugt `ModelComponentReadWriteTool` verwenden. Normale Pflichtwertprüfung, Standardwerte, feste Werte, Behaviors und Berechtigungen gelten beim Speichern. Registry-Zugehörigkeit, Zeilenform und Feldnamen werden für die gesamte Eingabe vor dem ersten Schreiben geprüft. Spalten, Filter, Relationspfadfelder, verschachtelte DataSheets und nicht registrierte Ziele werden abgelehnt. Verknüpfte Objekte separat importieren.

**Speicherlogik und Ergebnis.** Zeilen ohne UID werden erstellt. Angegebene UIDs verwenden normales `dataSave()`-Upsert, keine reine Update-Logik. Für vorhandene Zeilen werden aktuelle Sperrzeitstempel geladen; eine nicht gefundene UID ist bei Objekten mit Konfliktprüfung ein Fehler. Listen werden der Reihe nach mit normalen Transaktionen je DataSheet gespeichert und sind nicht gemeinsam atomar. Das Markdown-Ergebnis nennt importierte Zeilenzahlen je Objekt; Fehler enthalten eine Exception.

## `NotesWriteTool`

**Alias:** `axenox.GenAI.NotesWriteTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CNotesWriteTool)

**Zweck.** Speichert eine typisierte langfristige Notiz für den aufrufenden Agenten und den authentifizierten Benutzer. Erinnerungen halten wiederverwendbaren Kontext fest; Vorschläge dokumentieren mögliche Verbesserungen, fehlende Tools oder andere Optimierungsmöglichkeiten für die Arbeit an einem Thema.

**Verwenden, wenn.** Ein Agent eine beständige Präferenz, Entscheidung oder andere wiederverwendbare Information über mehrere Unterhaltungen hinweg behalten soll. Verwenden Sie ein kurzes, stabiles Thema, damit spätere Schreibvorgänge die Notiz über ein exakt übereinstimmendes Thema ersetzen können, oder übergeben Sie die von einem Notiz-Tool gelieferte UID, um eine bekannte Notiz gezielt zu überschreiben.

**Nicht verwenden, wenn.** Speichern Sie keine Geheimnisse, vorübergehenden Gesprächsdetails oder Informationen, deren dauerhafte Speicherung der Benutzer weder angefordert hat noch erwarten würde.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `topic` | Ja | Kurzes Thema, das die Notiz innerhalb des aktuellen Benutzer- und Agentenbereichs identifiziert. |
| `note` | Ja | Vollständiger Notiztext. Er ersetzt den bestehenden Text, wenn das Thema bereits vorhanden ist. |
| `uid` | Nein | UID einer bekannten Notiz, die gezielt überschrieben werden soll. Die Notiz muss zum aktuellen Benutzer und Agenten gehören. |
| `type` | Nein | `memory` (Standardwert) für wiederverwendbaren Kontext oder `suggestion` für mögliche Verbesserungen und fehlende Fähigkeiten. |

**Ergebnis und Grenzen.** Wenn `uid` übergeben wird, überschreibt das Tool die passende Notiz im aktuellen Bereich mit dem übergebenen Thema und Text; eine unbekannte oder nicht zum Bereich gehörende UID erzeugt einen Nicht-gefunden-Fehler. Ohne `uid` aktualisiert das Tool eine exakte Themenübereinstimmung oder erstellt eine neue Notiz. Aktualisierungen enthalten alle mit der Notiz gelesenen Systemattribute, damit Zeitstempel-Konfliktprüfungen aktiv bleiben. Das Tool gibt die UID der gespeicherten Notiz zurück. Benutzer- und Agenten-UID werden aus der aktuellen Anfrage abgeleitet und können vom Modell nicht übergeben werden.

## `NotesReadTool`

**Alias:** `axenox.GenAI.NotesReadTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CNotesReadTool)

**Zweck.** Liest eine langfristige Notiz anhand ihrer UID für den aufrufenden Agenten und den authentifizierten Benutzer.

**Verwenden, wenn.** `NotesSearchTool` oder `NotesWriteTool` eine Notiz-UID geliefert hat und der Agent das vollständige Thema und den Text benötigt.

**Nicht verwenden, wenn.** Erraten Sie keine UIDs und verwenden Sie dieses Tool nicht zum Ermitteln von Notizen. Suchen Sie zuerst, wenn die relevante UID unbekannt ist.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `note_uid` | Ja | UID der zu lesenden Notiz. |

**Ergebnis und Grenzen.** Das Ergebnis enthält Typ, Thema und vollständigen Notiztext als Markdown. Die Abfrage enthält immer verborgene Benutzer- und Agentenfilter. Fehlende und nicht zum Bereich gehörende UIDs erzeugen denselben Nicht-gefunden-Fehler, um Informationslecks zu verhindern.

## `NotesSearchTool`

**Alias:** `axenox.GenAI.NotesSearchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CNotesSearchTool)

**Zweck.** Durchsucht Themen und Texte langfristiger Notizen für den aufrufenden Agenten und den authentifizierten Benutzer.

**Verwenden, wenn.** Der Agent vor einer Antwort oder Aktualisierung feststellen muss, ob ein relevantes Gedächtnis vorhanden ist.

**Nicht verwenden, wenn.** Ist eine Notiz-UID bereits bekannt, verwenden Sie direkt `NotesReadTool`.

| Konfiguration | Standardwert | Beschreibung |
| --- | --- | --- |
| `excerpt_length` | `300` | Maximale Anzahl an Zeichen des Notiztextes in jedem Treffer. Muss größer als null sein. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `query` | Nein | Text oder Zahl für die Suche in Notizthemen oder Notiztexten. Leer lassen, um alle Notizen zurückzugeben. |
| `type` | Nein | Speichertyp: `all` (Standardwert), `memory` oder `suggestion`. Dies ist keine thematische Kategorie; Begriffe wie `attribute` gehören in `query`. Unbekannte Werte werden wie `all` behandelt. |

**Ergebnis und Grenzen.** Jeder Treffer enthält UID, Typ, Thema und einen durch `excerpt_length` begrenzten einzeiligen Auszug. Wenn der Suchtext wörtlich im Notiztext vorkommt, wird der Auszug um ihn herum gebildet. So kann das Modell die relevante UID auswählen, bevor es den vollständigen Inhalt mit `NotesReadTool` lädt. Das Tool durchsucht niemals Notizen eines anderen Benutzers oder Agenten.

## `GetTimeTool`

**Alias:** `axenox.GenAI.GetTimeTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CGetTimeTool)

**Zweck.** Gibt das aktuelle Serverdatum und die aktuelle Serverzeit als ExFace-Datums-/Zeitwert zurück.

**Verwenden, wenn.** Die Antwort von „jetzt“, einem relativen Datum, einer Frist oder einer Planungslogik abhängt. Durch den Aufruf des Tools wird vermieden, veralteten Modellkontext oder eine Client-Uhr in einer anderen Zeitzone zu verwenden.

**Verwendung.** Stellen Sie das Tool ohne prototypspezifische Konfiguration oder Argumente bereit. Das Ergebnis ist der aktuelle Serverwert; die Anweisungen des Agenten sollten die relevante Zeitzone erläutern, wenn Benutzer den Wert unterschiedlich interpretieren könnten.

## `GetDocsTool`

**Alias:** `axenox.GenAI.GetDocsTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CGetDocsTool)

**Zweck.** Lädt über die Dokumentations-Facade eine ExFace-Dokumentationsseite als Markdown.

**Verwenden, wenn.** Dem Agenten ein Dokumentationslink oder eine URI vorliegt und er vor dem Antworten die detaillierte Seite benötigt. Das Tool ergänzt `AppDocsConcept`: Das Concept stellt eine kompakte Übersicht bereit, während dieses Tool nur den Links folgt, die für die aktuelle Frage relevant sind.

**Nicht verwenden, wenn.** Laden Sie nicht durch wiederholte Aufrufe einen vollständigen Dokumentationsbaum vorab. Lesen Sie die kleinstmögliche Seite, die die Frage beantworten kann.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `uri` | Ja | Dokumentations-URI, üblicherweise unterhalb von `api/docs`. |

**Verwendung.** Das Modell übergibt eine lokale Dokumentations-URI, die mit `api/docs` beginnt. `AppDocsConcept` schlägt dem Agenten dieses Tool automatisch vor. Es muss daher nicht erneut konfiguriert werden, sofern Name oder Beschreibung nicht angepasst werden sollen.

**Ergebnis und Grenzen.** Das Ergebnis ist Markdown. PHP-Ziele werden mit dem Code-Markdown-Printer gerendert; andere Ziele werden von der Dokumentations-Facade aufgelöst. Absolute HTTPS-URLs, die in der integrierten Argumentvorlage erwähnt werden, werden derzeit von der Sicherheitsprüfung nicht akzeptiert.

## `GetLogEntryTool`

**Alias:** `axenox.GenAI.GetLogEntryTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CGetLogEntryTool)

**Zweck.** Lädt einen ExFace-Protokolleintrag und formatiert seine Details als Markdown.

**Verwenden, wenn.** Ein Support- oder Diagnoseagent eine bekannte Log-ID erklären, die zugehörige Exception untersuchen oder konkrete Laufzeitinformationen nutzen muss, um einen Fehler zu identifizieren.

**Nicht verwenden, wenn.** Stellen Sie es Agenten ohne betrieblichen Support-Anwendungsfall nicht bereit. Protokolldaten können interne Pfade, Benutzerdaten, Anfragewerte oder andere vertrauliche Details enthalten.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `LogId` | Ja | Von der Anwendung angezeigte Kennung des Protokolleintrags. |
| `LogFilePath` | Nein | Pfad der Protokolldatei relativ zur Installation. |

**Verwendung.** Das Modell übergibt die sichtbare `LogId` und nur bei Bedarf einen relativ zur Installation angegebenen Protokolldateipfad. Die Anweisungen des Agenten sollten das Modell verpflichten, den Eintrag vor der Diagnose zu lesen und keine nicht relevanten vertraulichen Werte wiederzugeben.

**Ergebnis und Grenzen.** `LogEntryMarkdownPrinter` erzeugt das Markdown-Ergebnis. Der Zugriff sollte auf Agenten und Benutzer mit einer geeigneten Support-Rolle beschränkt werden.

## `GetPrintPreviewTool`

**Alias:** `axenox.GenAI.GetPrintPreviewTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CGetPrintPreviewTool)

**Zweck.** Führt eine konfigurierte Druckaktion aus und gibt die gerenderte Dokumentvorschau als HTML zurück.

**Verwenden, wenn.** Der Agent den tatsächlichen Inhalt einer Rechnung, eines Berichts, Etiketts oder anderen Dokuments untersuchen muss, bevor er ihn zusammenfasst, prüft oder erörtert.

**Nicht verwenden, wenn.** Verwenden Sie es nicht lediglich zum Lesen von Objektattributen, die über `DataSheetReadTool` verfügbar sind. Das Rendern ist aufwendiger und kann den vollständigen Dokumentinhalt offenlegen.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `print_action` | Erforderlich | Alias der auszuführenden Druckaktion. |
| `print_data` | Optional | DataSheet-UXON, das als Eingabe für die Aktion verwendet wird. |
| `cache_previews` | `false` | Verwendet Vorschauen erneut, solange die relevanten Eingabezeilen unverändert bleiben. |

**Verwendung.** Konfigurieren Sie eine druckfähige `print_action` und eine eng gefilterte `print_data`-Vorlage. Mit `[#~argument:0#]`, `[#~argument:1#]` und den nachfolgenden Indizes fügen Sie Tool-Argumente ein. Bei einem Aufruf durch `ToolCallConcept` kann `[#~input:FIELD#]` ein Feld aus der ersten Eingabezeile lesen. Aktivieren Sie das Caching nur, wenn die Wiederverwendung von Vorschauen für die zugrunde liegenden Daten angemessen ist.

**Ergebnis und Grenzen.** Das Ergebnis ist der HTML-Body der Vorschau. Die konfigurierte Aktion muss das Rendern einer Vorschau unterstützen; die üblichen Aktionsberechtigungen bleiben wirksam.

## `ModelObjectInfoTool`

**Alias:** `axenox.GenAI.ModelObjectInfoTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelObjectInfoTool)

**Zweck.** Findet ExFace-Metaobjekte und gibt ihre Modelldokumentation zurück.

**Verwenden, wenn.** Der Agent einen Objektalias ermitteln, verfügbare Attribute und Relationen überprüfen oder ein Objekt verstehen muss, bevor er DataSheet-Abfragen oder UXON erstellt.

**Nicht verwenden, wenn.** Sind der genaue Typ und Selektor einer Komponente bekannt, die kein Objekt ist, führt `ModelComponentInfoTool` direkter zum Ziel.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `search_term` | Ja | Objekt-UID, vollständig qualifizierter Alias oder Text oder Zahl für die Suche in Objektnamen und -aliasen. |

**Verwendung.** Das Modell übergibt eine UID, einen vollständig qualifizierten Alias, einen Teilalias oder einen menschenlesbaren Namen. Werte, die mit `0x` beginnen, werden als UIDs behandelt. Wahrscheinliche vollständige Aliasse werden exakt abgeglichen; andere Werte durchsuchen Objektnamen und -aliasse.

**Ergebnis und Grenzen.** Exakte Treffer werden zuerst ausgegeben, gefolgt von erzeugtem Markdown für jeden Treffer. Allgemeine Begriffe können mehrere Objekte zurückgeben; verwenden Sie daher den spezifischsten bekannten Selektor.

## `ModelSearchTool`

**Alias:** `axenox.GenAI.ModelSearchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelSearchTool)

**Zweck.** Durchsucht das ExFace-Metamodell nach Verwendungsstellen und Referenzen über das vordefinierte Objekt `exface.Core.SEARCH_RESULT`.

**Verwenden, wenn.** Der Agent herausfinden soll, wo ein Objektalias, Aktionsalias, Seitenalias oder ein anderer Modellbegriff in Model-UXON verwendet wird.

**Nicht verwenden, wenn.** Verwenden Sie das Tool nicht für allgemeine Business-Datenabfragen. Nutzen Sie `DataSheetReadTool`, wenn Sie ein frei konfigurierbares Objekt oder abweichende Spalten benötigen.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `search_query` | Ja | Text oder Zahl für die Suche im Modell-UXON. |
| `component` | Nein | Exakter Komponententypfilter, beispielsweise `object`, `attribute`, `page` oder `action`. Verwendet wie `ModelComponentInfoTool` den Core-Enum `ModelComponentDataType` mit allen installierten Schlüsseln der Component Registry. |
| `rows_limit` | Nein | Optionale maximale Zeilenanzahl. Standard ist `50`. |
| `rows_offset` | Nein | Optionaler Pagination-Offset. Standard ist `0`. |

**Verwendung.** Das Tool liest `exface.Core.SEARCH_RESULT` mit vordefinierten Spalten und einem UXON-Suchfilter. Sie übergeben den Suchbegriff und optional einen Registry-Komponentenschlüssel, um `COMPONENT` auf exakte Gleichheit zu filtern. Das Argument `component` ersetzt `object_type`; passen Sie bestehende Tool-Argumentkonfigurationen entsprechend an.

**So sieht es aus.** Die KI gibt einen Suchbegriff ein, zum Beispiel `search_query = "\"exface.Core.USER\""`, und bekommt dazu passende Verwendungs-Trefferzeilen zurück.

**Ergebnis und Grenzen.** Das Ergebnis ist eine Markdown-Tabelle mit Komponente, Selektor, Name und Fundstelle. Jeder Komponentenwert in `SEARCH_RESULT` muss einem Schlüssel in der Component Registry entsprechen. Die derzeit deklarierten Argumente `rows_limit` und `rows_offset` werden von diesem Tool nicht angewendet.

## `ModelComponentSearchTool`

**Alias:** `axenox.GenAI.ModelComponentSearchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelComponentSearchTool)

**Zweck.** Durchsucht die kombinierte Component Registry der Installation nach Komponentenschlüsseln und gibt vollständige Treffer einschließlich der Metadaten installierter Apps zurück.

**Verwenden, wenn.** Der Agent Komponententypen, ihre Modellobjekte, Prototypordner, Selektoren, Dokumentationslinks oder andere registrierte Eigenschaften ermitteln soll.

**Nicht verwenden, wenn.** Für einzelne Modelldatensätze, Verwendungsstellen oder PHP-Prototypen das entsprechende Modell- oder Prototypsuchtool verwenden.

**Konfiguration.** Es ist nur die allgemeine Tool-Konfiguration nötig:

```json
{
  "alias": "axenox.GenAI.ModelComponentSearchTool",
  "name": "SearchComponents"
}
```

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `search_query` | Nein | Wörtlicher Teil eines Komponentenschlüssels, etwa `ai_` oder `object`, ohne Beachtung der Groß-/Kleinschreibung. Umgebende Leerzeichen werden entfernt. Fehlende, nullwertige, leere oder nur aus Leerraum bestehende Abfragen liefern die gesamte Registry. |

**Ergebnis und Grenzen.** Ein JSON-Objekt ordnet passenden Komponentenschlüsseln alle registrierten Metadaten zu. Ohne Treffer wird `{}` zurückgegeben. Nur Schlüssel werden durchsucht, nicht Namen, Beschreibungen oder verschachtelte Metadaten. Ergebnisse werden weder paginiert noch gekürzt. Die Quellenverwaltung der Installation (`SOURCES`) ist nicht enthalten. Das Tool liest nur Registry-Metadaten; Modelldatensätze werden weder gelesen noch geändert.

## `ModelComponentInfoTool`

**Alias:** `axenox.GenAI.ModelComponentInfoTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelComponentInfoTool)

**Zweck.** Gibt Registry-Dokumentation für eine bekannte ExFace-Modellkomponente zurück, beispielsweise eine Aktion, ein Objekt oder eine Seite.

**Verwenden, wenn.** Komponententyp und Selektor bereits bekannt sind und der Agent verbindliche Metadaten benötigt, bevor er die Komponente referenziert oder konfiguriert.

**Nicht verwenden, wenn.** Dieses Tool ist keine breit angelegte Ermittlungssuche. Verwenden Sie `ModelObjectInfoTool`, wenn ein Objekt noch identifiziert werden muss, oder ein spezialisiertes Widget-Tool für Widget-Details.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `component` | Ja | Komponententyp, beispielsweise `action`, `object` oder `page`. Verwendet den Core-Enum `ModelComponentDataType`, einschließlich der Komponentenschlüssel installierter Apps. |
| `selector` | Ja | Alias oder Selektor der Komponente. |

**Verwendung.** Das Modell übergibt den Registry-Komponententyp und seinen Selektor. Verwenden Sie nach Möglichkeit kanonische Aliasse.

**Ergebnis und Grenzen.** Das Ergebnis ist die von der Komponenten-Registry zurückgegebene Dokumentation. Unbekannte Komponententypen oder Selektoren können nicht aufgelöst werden. Fehlende Komponenten und nicht verfügbare Dokumentation werden als behebbare Tool-Warnungen statt als kritische Fehler gemeldet; der Agent kann den Selektor korrigieren und es erneut versuchen. Unerwartete Betriebsfehler bleiben Fehler.

## `ModelPrototypeSearchTool`

**Alias:** `axenox.GenAI.ModelPrototypeSearchTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelPrototypeSearchTool)

**Zweck.** Sucht UXON-Prototypklassen eines Komponententyps anhand ihres Alias.

**Verwenden, wenn.** Der Agent die Art der Komponente kennt, beispielsweise Aktion, Behavior oder Datentyp, aber den Prototypselektor ermitteln muss, bevor er UXON erstellt.

**Nicht verwenden, wenn.** Ist die PHP-Klasse oder der Pfad zur Prototypdatei bereits bekannt, verwenden Sie direkt `ModelPrototypeInfoTool`.

| UXON-Eigenschaft | Standard | Beschreibung |
| --- | --- | --- |
| `include_prototype_info_if_not_more_results_than` | `1` | Hängt automatisch die Ausgabe von `ModelPrototypeInfoTool` an, wenn die Suche höchstens so viele Treffer liefert. Mit `0` wird die Erweiterung deaktiviert. |

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `search_query` | Ja | Text oder Zahl für die Suche in Prototypaliasen ohne Namespace. |
| `component` | Ja | Durchsuchbarer Komponententyp, beispielsweise `action`, `behavior` oder `data_type`. |
| `rows_limit` | Nein | Optionale maximale Zeilenanzahl. Standard ist `50`. |
| `rows_offset` | Nein | Optionaler Pagination-Offset. Standard ist `0`. |

**Verwendung.** Übergeben Sie einen Komponententyp und das spezifischste bekannte Aliasfragment. Standardmäßig enthält ein einzelner Treffer sowohl die Suchzeile als auch die UXON-Dokumentation des Prototyps, sodass kein zweiter Tool-Aufruf erforderlich ist.

**Ergebnis und Grenzen.** Das Ergebnis ist eine Markdown-Tabelle mit Prototypselektoren. Wird der konfigurierte Trefferschwellwert eingehalten, wird die zugehörige UXON-Prototypdokumentation angehängt. Breite Suchen geben nur die Tabelle zurück, sofern der Schwellwert nicht erhöht wurde.

## `ModelPrototypeInfoTool`

**Alias:** `axenox.GenAI.ModelPrototypeInfoTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelPrototypeInfoTool)

**Zweck.** Erzeugt Dokumentation für die konfigurierbaren UXON-Eigenschaften eines PHP-Prototyps.

**Verwenden, wenn.** Der Agent UXON für eine Aktion, ein Widget, Behavior, einen Connector, Datentyp, ein Tool, Concept oder einen anderen Prototyp erstellen oder bearbeiten wird und zuvor verfügbare Eigenschaften, Typen, Standardwerte und Beschreibungen prüfen muss.

**Nicht verwenden, wenn.** Dieses Tool dokumentiert eine Prototypklasse, keine konkrete Seiteninstanz oder ein Metaobjekt. Verwenden Sie für diese Fälle `UiWidgetInfoTool` beziehungsweise `ModelObjectInfoTool`.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `selector` | Ja | PHP-Klassenname oder Pfad zur Prototypdatei. |

**Verwendung.** Das Modell übergibt entweder eine vollständig qualifizierte PHP-Klasse, die mit `\` beginnt, oder einen PHP-Dateipfad relativ zum Vendor-Verzeichnis. Aliasse werden derzeit nicht als Selektoren unterstützt.

**Ergebnis und Grenzen.** `UxonPrototypeMarkdownPrinter` gibt die Prototypbeschreibung und indizierte UXON-Eigenschaften zurück. Die Qualität des Ergebnisses hängt davon ab, ob die Annotationen des Prototyps im Modell verfügbar sind.

## `UxonAutosuggestTool`

**Alias:** `axenox.GenAI.UxonAutosuggestTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CUxonAutosuggestTool)

**Zweck.** Gibt dieselben kontextabhängigen Eigenschaftsnamen, Werte, Vorlagen, Presets, Details und Modelleinträge zurück wie die Autosuggest-Funktion des UXON-Editors.

**Verwenden, wenn.** Ein Agent UXON erstellt oder bearbeitet und gültige Eigenschaften oder Werte für einen bestimmten Knoten ermitteln muss. Das Tool ist besonders hilfreich vor dem Erzeugen von Attributen, Relationen, Komponenten-Aliassen, Enum-Werten oder verschachtelten UXON-Strukturen.

**Nicht verwenden, wenn.** Verwenden Sie Autosuggest nicht als abschließende Validierung und gehen Sie nicht davon aus, dass jeder Vorschlag außerhalb des übergebenen Kontexts gültig ist. Verwenden Sie nach dem Zusammenstellen des UXON das `UxonValidateTool`.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `uxon` | Ja | Vollständiges UXON-Objekt, das bearbeitet wird. |
| `path` | Ja | Array aus Eigenschaftsnamen und Array-Indizes vom Wurzelknoten bis zum bearbeiteten Knoten. |
| `input` | Ja | Vorschlagstyp: `field`, `value`, `preset`, `details` oder `modelbrowser`. |
| `text` | Nein | Bisher eingegebener Text zum Filtern von Wert- und Model-Browser-Vorschlägen. |
| `object` | Nein | Alias oder UID des Wurzel-Metaobjekts, das den Objektkontext bereitstellt. |
| `prototype` | Nein | Vollqualifizierte Wurzel-Prototypklasse oder PHP-Dateipfad relativ zum Vendor-Verzeichnis. |
| `schema` | Nein | UXON-Schemaklasse oder Schemaname zur Interpretation des UXON. Ohne Angabe, bei `null` oder einem leeren Wert wird das allgemeine UXON-Schema verwendet. |

**Verwendung.** Übergeben Sie das vollständige aktuelle UXON, da Eigenschaften auf derselben oder einer übergeordneten Ebene den zutreffenden Prototyp und gültige Werte bestimmen können. Verwenden Sie `field` für Eigenschaftsnamen und Vorlagen sowie `value` für Werte der durch `path` adressierten Eigenschaft. `preset` liefert vordefinierte Strukturen, `details` Eigenschaftsdokumentation und `modelbrowser` strukturierte Metamodell-Einträge. Geben Sie verlässlichen Objekt- und Prototypkontext an, wann immer dieser verfügbar ist.

**Ergebnis und Grenzen.** Das Ergebnis ist das vom Core-Action `UxonAutosuggest` erzeugte JSON. Feldvorschläge enthalten `values` und `templates`, Wertvorschläge enthalten `values`; Preset-, Detail- und Model-Browser-Aufrufe liefern modusspezifische Strukturen. Leere Vorschläge können bedeuten, dass für den übergebenen Kontext kein Wert bekannt ist. Fehler des Actions werden als Tool-Fehler zurückgegeben.

## `UxonValidateTool`

**Alias:** `axenox.GenAI.UxonValidateTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CUxonValidateTool)

**Zweck.** Validiert erzeugtes UXON und gibt strukturierte Diagnosen zurück, mit denen ein Agent wahrscheinliche Konfigurationsfehler korrigieren kann.

**Verwenden, wenn.** Ein Agent UXON für ein Widget, eine Aktion, ein Behavior, einen Connector oder einen anderen konfigurierbaren Prototyp erstellt oder verändert hat. Rufen Sie das Tool vor der Rückgabe oder Anwendung des UXON auf, wenn das relevante Schema oder der Prototypkontext bekannt ist.

**Nicht verwenden, wenn.** Behandeln Sie das Ergebnis nicht als verbindliche Laufzeitvalidierung. Der Validator erzeugt Modellkomponenten als Attrappen und kann dadurch Fehlalarme melden oder kontextabhängige Fehler übersehen.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `uxon` | Ja | Zu validierendes UXON-Objekt. |
| `schema` | Nein | UXON-Schemaklasse oder Schemaname zur Interpretation des UXON. |
| `object` | Nein | Alias oder UID des Wurzel-Metaobjekts, das den Objektkontext bereitstellt. |
| `prototype` | Nein | Vollqualifizierte Wurzel-Prototypklasse oder PHP-Dateipfad relativ zum Vendor-Verzeichnis. |

**Verwendung.** Übergeben Sie das erzeugte UXON und so viel verlässlichen Kontext wie verfügbar. Ein Prototyp kann als `\exface\Core\Widgets\DataTable` oder `exface/core/Widgets/DataTable.php` angegeben werden. Der explizite Tool-Aufruf führt die Validierung immer aus und wird nicht durch die vom Editor-Action verwendete Einstellung `DEBUG.AUTOMATIC_UXON_VALIDATION` deaktiviert.

**Ergebnis und Grenzen.** Das Ergebnis ist ein JSON-Array aus Objekten mit den Eigenschaften `path` und `message`. Ein leeres Array bedeutet, dass keine Probleme erkannt wurden, nicht dass das UXON garantiert funktioniert. Ungültige Tool-Eingaben oder ein Fehler des Validators werden als Tool-Fehler zurückgegeben.

## `ModelWidgetTypeInfoTool`

**Alias:** `axenox.GenAI.ModelWidgetTypeInfoTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CModelWidgetTypeInfoTool)

**Zweck.** Dokumentiert einen Widget-Typ einschließlich seiner UXON-Eigenschaften, aufrufbaren Widget-Funktionen und Presets.

**Verwenden, wenn.** Der Agent Widget-UXON entwirft und Widget-spezifische Informationen benötigt, die über eine allgemeine Liste von Prototyp-Eigenschaften hinausgehen.

**Nicht verwenden, wenn.** Verwenden Sie es nicht, um das aktuelle UXON einer konkreten Seite oder eines Dialogs zu untersuchen. Nutzen Sie `UiWidgetInfoTool` für ein über eine URL erreichtes instanziiertes Widget.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `path` | Ja | PHP-Dateipfad des Widgets oder ein unterstützter Core-Widget-Typ. |

**Verwendung.** Das Modell übergibt den PHP-Dateipfad des Widgets oder einen unterstützten Core-Widget-Typ. Ein Dateipfad ist der eindeutigste Selektor.

**Ergebnis und Grenzen.** Das Tool kombiniert indizierte UXON-Annotationen mit Metadaten zu Widget-Funktionen und Presets. Fehlende oder unvollständige Modellannotationen führen zu unvollständiger Dokumentation.

## `UiOverviewTool`

**Alias:** `axenox.GenAI.UiOverviewTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CUiOverviewTool)

**Zweck.** Erzeugt eine Markdown-Übersicht der Menüseiten und Bildschirme einer bestimmten App. Der Linkabschnitt kann das vollständige Servermenü oder nur Seiten der angeforderten App anzeigen; ausführliche Beschreibungen umfassen immer nur die Seiten der angeforderten App und die von ihnen erreichbaren Dialoge.

**Verwenden, wenn.** Der Agent verstehen muss, welche Bildschirme eine App anbietet, was ein Benutzer dort tun kann und wie er zu weiteren Seiten navigiert. Die Seiten-Links im Menü können an `UiWidgetInfoTool` übergeben werden, um Details zu untersuchen.

**Nicht verwenden, wenn.** Um das UXON einer einzelnen, bereits bekannten Seite oder eines Dialogs zu untersuchen, verwenden Sie `UiWidgetInfoTool` direkt.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `app` | Ja | Alias der App, deren Seiten ausführlich beschrieben werden (zum Beispiel `exface.Core`). |
| `depth` | Nein | Ob Dialoge beschrieben werden, die über Schaltflächen innerhalb der Seiten der App geöffnet werden. Erlaubte Werte: `0` = nur Seiten (Dialog-Schaltflächen werden markiert, Dialoge nicht beschrieben), `1` = Seiten und direkt von dort geöffnete Dialoge. Standardwert `1`; höhere Werte werden auf `1` reduziert. |
| `full_menu` | Nein | Ob das vollständige hierarchische Servermenü statt nur der Seiten der angeforderten App ausgegeben wird. Standardwert `true`. Ausführliche Bildschirmbeschreibungen bleiben auf die angeforderte App beschränkt. |

**Verwendung.** Das Modell übergibt den App-Alias und optional eine Rekursionstiefe sowie den Menüumfang. Standardmäßig wird das vollständige Servermenü ausgegeben; setzen Sie `full_menu` für eine reine App-Seitenliste auf `false`. Ausführliche Bildschirmbeschreibungen werden immer auf die angeforderte App gefiltert.

**Ergebnis und Grenzen.** Jedes Bildschirm-Kapitel listet die auf dem Bildschirm gezeigten Metaobjekte auf und gruppiert verfügbare Schaltflächen nach ihrem effektiven Eingabe-Widget. Die Eingabe-Widget-Gruppen werden nach ihrer Widget-Bezeichnung sortiert. Kann ein Eingabe-Widget nicht aufgelöst werden, bleibt seine Schaltfläche in einer Gruppe für unbekannte Eingaben erhalten und der technische Fehler wird protokolliert, ohne eine Ergebniswarnung hinzuzufügen. Generierte Konfiguratordialoge, Nachschlageschaltflächen und -dialoge von `InputComboTable` sowie wiederkehrende automatisch hinzugefügte Aktionen wie globale Aktionen, Suche, Zurücksetzen und Kontexthilfe werden ausgelassen. Bei `depth` `1` werden andere, direkt von Seiten geöffnete Dialoge dokumentiert; darin verschachtelte Dialoge werden nur markiert; nur im Menü sichtbare Seiten erscheinen in der Übersicht. Erfolgreiche Ergebnisse werden in einem Workbench-Cache-Pool nach App, Argumenten, angemeldetem Benutzer und Gebietsschema zwischengespeichert. Änderungen an Seiten- und Aktionsmodellen invalidieren diesen Cache über die Cache-löschenden Core-Verhalten; Teilergebnisse mit Warnungen werden nicht zwischengespeichert. Kann ein einzelner Menüeintrag, eine Seite, ein Widget, eine Aktion oder ein Dialog nicht geladen werden, überspringt das Tool dieses Element, rendert die restliche Übersicht weiter und gibt eine knappe, deduplizierte Warnung zusammen mit dem Teilergebnis zurück. Technische Ausnahmedetails werden im Protokoll statt im Tool-Ergebnis ausgegeben.

## `UiWidgetInfoTool`

**Alias:** `axenox.GenAI.UiWidgetInfoTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CUiWidgetInfoTool)

**Zweck.** Lädt über eine ExFace-Facade das UXON-Modell und die Markdown-Beschreibung einer konkreten Seite, eines Dialogs oder eines verschachtelten Widgets und validiert dessen serverseitiges Rendering.

**Verwenden, wenn.** Der Agent die aktuelle UI-Struktur verstehen muss, bevor er eine Seite ändert, auf sichtbare Bedienelemente verweist oder eine Widget-Konfiguration diagnostiziert.

**Nicht verwenden, wenn.** Werden nur die allgemeinen Eigenschaften eines Widget-Typs benötigt, verwenden Sie stattdessen `ModelWidgetTypeInfoTool`. Laden Sie nicht eine vollständige Seite, wenn der relevante Teil gezielt über eine bekannte `widget_id` ausgewählt werden kann.

| Argument | Erforderlich | Beschreibung |
| --- | --- | --- |
| `url` | Ja | Seitenalias, Facade-URL oder Abfragezeichenfolge. |
| `widget_id` | Nein | ID eines verschachtelten Widgets; weglassen, um das Root-Widget zu dokumentieren. |

**Verwendung.** Das Modell übergibt einen Seitenalias, eine Facade-URL oder eine Abfragezeichenfolge und kann optional eine verschachtelte `widget_id` auswählen. Die URL muss von einer Facade auflösbar sein, die die Widget-Suche unterstützt. Bei AJAX-Facades prüft das Tool zusätzlich, ob das Widget gerendert werden kann.

**Ergebnis und Grenzen.** Ein gültiges Ergebnis beschreibt das aufgelöste Widget und sein UXON. Fehlende Seiten, unbekannte Widget-IDs, nicht unterstütztes Routing, ungültige Widget-Konfigurationen und serverseitige Rendering-Fehler erzeugen ein ausdrückliches Validierungsergebnis `PAGE INVALID` mit einem anklickbaren Log-Link und einer unkritischen Tool-Warnung. Die zugrunde liegende Seiten-Exception wird mit ihrem ursprünglichen Schweregrad protokolliert; eine ungültige Seite markiert daher nicht fälschlich das Validierungs-Tool selbst als defekt. Diese Validierung führt das erzeugte JavaScript nicht in einem Browser aus, sendet keine nachfolgenden AJAX-Anfragen und erkennt keine Fehler, die ausschließlich zur Laufzeit im Browser auftreten.

## `MockTool`

**Alias:** `axenox.GenAI.MockTool` | [UXON-Prototyp](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CTools%5CMockTool)

**Zweck.** Gibt vordefinierte Inhalte zurück, ohne den tatsächlichen Vorgang auszuführen, für den ein Tool steht.

**Verwenden, wenn.** Agententests und Prompt-Entwicklung deterministische Ausgaben benötigen oder ein Workflow bewertet werden muss, bevor die echte Integration verfügbar ist.

**Nicht verwenden, wenn.** Mock-Ausgaben sind keine produktive Datenquelle und dürfen nicht als aktueller Systemzustand dargestellt werden.

| UXON-Eigenschaft | Beschreibung |
| --- | --- |
| `request_response_pairs` | Geordnete Anfrage-Matcher und ihre Antworten; der erste Treffer gewinnt. |
| `sample_response` | Ersatzantwort, wenn kein Paar übereinstimmt. |

**Verwendung.** Konfigurieren Sie `sample_response` als deterministische Ersatzantwort und überschreiben Sie die Argumentdefinition so, dass sie dem getesteten Tool entspricht. `request_response_pairs` ist im UXON-Editor auffindbar, doch die Konvertierungsimplementierung ist unvollständig.

**Ergebnis und Grenzen.** Das Tool gibt Markdown aus der ausgewählten Mock-Antwort zurück. Bis die Verarbeitung von Anfrage-Antwort-Paaren korrigiert ist, sollten Sie sich für vorhersehbares Verhalten auf `sample_response` verlassen.

## Fehlerverhalten

Tools geben einen typisierten Wert gemeinsam mit keiner, einer oder mehreren Exceptions zurück. Laufzeitfehler umfassen ungültige Argumente, abgelehnte Pfade, fehlgeschlagene Befehle, Ein-/Ausgabefehler und ungültige Modelloperationen. Warnungen können Teilergebnisse oder fehlende optionale Daten darstellen. Prompt-Implementierungen können diese Exceptions dem LLM als Warnungen anzeigen.

Der Tool-Zugriff ersetzt nicht die ExFace-Autorisierung. Datenoperationen, Aktionen, Facades, Protokolle, Dateien und Befehle müssen weiterhin auf die Berechtigungen und Pfade beschränkt werden, die für den Anwendungsfall des Agenten erforderlich sind.