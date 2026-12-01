# MCP-Konversationsprotokoll

[English](../../../MCP/MCP_conversation_logging.md)

## Was die Konversationsübersicht aufzeichnet

Öffnen Sie in Power UI **Administration → AI → MCP Servers**. Wählen Sie den Endpoint und
öffnen Sie **Details** für eine protokollierte Konversation. Unter **Conversation** sehen Sie
Nachrichten und Warnungen; unter **Tool calls** finden Sie einzelne Aufrufe und ihre Argumente.

MCP verwendet die gemeinsame Konversationsübersicht ohne LLM-Verbindung. Jede `tools/call`-Anfrage
erzeugt **vor** SDK-Validierung oder Ausführung eine `tool`-Nachricht. Das typisierte Ergebnis
ergänzt dieselbe Nachricht. Gleichzeitige Anfragen bleiben getrennte Nachrichten. Detaildatensätze
zeigen `IN_PROGRESS`, `SUCCEEDED` oder `FAILED`; eine unvollständige kombinierte Nachricht bedeutet
lediglich, dass der Abschluss nicht protokolliert wurde, nicht dass eine Wiederholung sicher ist.

Parallele Anfragen duerfen dieselbe Nachrichtensequenznummer haben. Jede Konversationsinstanz
liest beim Laden ihrer Metadaten das aktuelle Maximum und zaehlt danach lokal weiter; ein
gemeinsamer Sequenzzaehler wird nicht gespeichert. Der Verlauf wird nach Sequenz und danach nach
Nachrichten-UID sortiert. Ergebnisse werden ueber Nachrichten- und Aufrufidentitaeten zugeordnet,
nicht ueber Sequenznummern.
Dies ist keine globale zeitliche Reihenfolge: Eine Anfrage mit einem aelteren geladenen Maximum
kann spaeter mit einer kleineren Sequenz speichern. Zur zeitlichen Einordnung dienen die Zeitstempel.

Konversationen haben `TYPE = mcp`, eine explizite `TOPIC_ID` und einen deterministischen Titel aus
Endpoint-Name, erstem angefragten Tool und Startzeit. Sie enthalten nur für das Framework sichtbare
Anfragen und Ergebnisse, keine externen KI-Instructions, Benutzerprompts, Antworten, Tokenzahlen
oder Abrechnungsdaten. Ohne explizite Chat-ID ist das Protokoll eine **MCP-Sitzung**, nicht genau ein
VS-Code-Chat.

## Konversationsgruppierung konfigurieren

Diese optionalen Eigenschaften stehen in `CONFIG_UXON` der Endpoint-Version. Die Einrichtung
des Endpoints beschreibt [CLI-MCP-Server verwenden](Using_CLI_MCP_servers.md).

| UXON-Eigenschaft | Standard | Bedeutung |
| --- | --- | --- |
| `conversation_inactivity_timeout_seconds` | `300` | Positives ganzzahliges Inaktivitätsfenster, das bei jedem Anfrageeingang verlängert wird. An der Grenze beginnt eine neue Konversation. |
| `conversation_grouping_scope` | `"session"` | `"session"` trennt MCP-Sitzungen; `"user"` kombiniert Sitzungen desselben authentifizierten Benutzers und derselben exakten Endpoint-Version. |
| `devmode` | `false` | Neue Konversationen unabhängig von einer Modellverbindung als Entwicklungsaktivität kennzeichnen. Bestehende behalten ihre Klassifizierung. |

Beispielsweise gehören Anfragen um 14:00, 14:04 und 14:08 zusammen; um 14:14 beginnt eine neue
Konversation. Benutzergruppierung kann parallele Clients und Chats zusammenfassen. Die Grenzen
von Endpoint-Version und authentifiziertem Benutzer gelten immer. `TOPIC_ID` dient der Korrelation,
niemals als Berechtigungsnachweis. Eindeutige aktive Gruppenschlüssel und bedingte DataSheet-Updates
sichern die Gruppenvergabe, ohne während der Tool-Ausführung eine Transaktion offen zu halten.
Titeländerungen und Bewertungen beeinflussen die Aktivitätszeit nicht.

Clients können eine nicht leere Zeichenkette als `_meta["axenox.GenAI/chat_id"]` übermitteln.
Unterschiedliche Chat-IDs werden innerhalb des konfigurierten Bereichs nie zusammengeführt;
Gruppen mit Chat-ID laufen nicht ab. Es wird nicht angenommen, dass VS Code diese Erweiterung
automatisch sendet. Fortschrittstokens, Anfrage-IDs und Clientnamen sind keine Chat-IDs.
Bei modernen zustandslosen STDIO-Anfragen bildet eine UUID je Prozess/Verbindung die Sitzungsgrenze;
die native SDK-Sitzungs-UUID je Anfrage wird separat gespeichert. JSON-RPC-Anfrage-IDs behalten
ihren Zeichenketten-/Ganzzahltyp und sind keine Ausführungsidentitäten.

## Abgelehnte Aufrufe und Protokollierungsfehler

Beobachtbare Ablehnungen unbekannter Tools oder ungültiger Schemas werden als fehlgeschlagene
Versuche mit korrigierenden Warnungen gespeichert, ohne Tool-Ausführung oder separate
Konversationsfehler. Tool-Berechtigungsablehnungen folgen derselben Regel, ohne geschützte Details
zu speichern oder Endpoint-Zugriff zu gewähren. Für ungültige Eingaben, die vor Entstehung eines
SDK-`CallToolRequest` abgewiesen werden, wird kein Tool-Eintrag zugesichert.

Das initiale Schreiben der kombinierten Nachricht ist zwingend: Schlägt es fehl, wird die
Ausführung gesperrt. Fehler beim Schreiben von Details oder Abschlüssen werden unabhängig gemeldet
und verwerfen keine bereits im Speicher vorhandenen Ergebnisse. Konvertierungs-/Übertragungsfehler
behalten das ursprüngliche Ausführungsergebnis bei. Protokollierungsfehler lösen keine automatische
Wiederholung, Datenreparatur oder erneute Seiteneffekte aus. Echte Ausführungs- und Infrastrukturfehler
erscheinen als separate Konversationsfehler, soweit die Speicherung noch verfügbar ist.

## Argumenttreue und Lebenszyklus

Argumentbindung, Standardwerte und Parameter-Parsing liegen in der gemeinsamen Tool-Methode
`normalizeArguments()`, aufgerufen durch den Task-Handler statt durch den MCP-Adapter.
Nur ausgelassene Parameter erhalten Standardwerte. Ausgelassene optionale Parameter ohne
Standardwert werden `null`; explizites `null` bleibt bei optionalen Parametern erhalten und
wird bei Pflichtparametern abgewiesen. Pflichtparameter mit Standardwert duerfen ausgelassen
werden. Das angebotene MCP-Schema folgt dieser Regel, erhaelt benutzerdefinierte Schemas und
erlaubt `null` fuer optionale Parameter. Unbekannte Argumente, fehlende Pflichtwerte und
Parameter-Parsingfehler verhindern den Aufruf.

Ursprüngliche, im SDK sichtbare benannte Argumente und separat geparste positionale
Ausführungsargumente werden gespeichert. Für die Schema-Validierung erhält SDK 0.10 verschachtelte
JSON-Objekte als `stdClass` und JSON-Arrays als PHP-Listen; `{}` und `[]` bleiben unterscheidbar. Erneut
kodierte SDK-Argumente sind nicht das ursprüngliche rohe JSON. GenAI ersetzt weder das SDK-Framing
noch beansprucht es für diese Eingaben Originaltreue auf Transportebene.

SDK-Events öffnen einen authentifizierten Empfangs-Scope, speichern die Anfrage und schließen
diese Workbench. Eine operationslokale Bridge bindet skalare Korrelationsdaten an die tatsächliche
Anfrage und deren Ausführungs-Fiber. Die Ausführung öffnet eine neue authentifizierte Workbench
und lädt die autorisierte Konversation. Die langlebige Bridge hält keine Workbench-, Task-Handler-,
Tool- oder Konversationsinstanzen; Operationsdaten werden bei SDK-Antwort oder -Fehler entfernt.
Schema-Validierung und Protokollantworten bleiben Aufgabe des offiziellen SDK.

Tools erhalten einen `axenox\GenAI\Common\Mcp\AiMcpTask`, der Core-`GenericTask` erweitert.
Das optionale dritte Konstruktorargument ist ein `UxonObject`, das über die geerbte Methode
`importUxonObject()` importiert wird. Typisierte Eigenschaften mit geschützten, UXON-annotierten
Settern stellen `endpoint_selector`, `conversation_id`, `message_id`, `call_id`, `mcp_session_id`,
`mcp_request_id` und `mcp_chat_id` bereit. Der Export erhält diese Werte und generische Task-Eingaben.
Der Aufruf-Handler überträgt vertrauenswürdige Bridge-Metadaten explizit in diese UXON; Tool-Argumente
des Clients werden nicht als Task-Konfiguration importiert. Optionale IDs sind standardmäßig
`null`; Anfrage-IDs behalten ihren Zeichenketten-/Ganzzahltyp.

Automatische Prüfungen und Tests in einer laufenden Installation beschreibt
[Konversationsprotokoll prüfen](Testing_MCP_Servers.md#konversationsprotokoll-prüfen).