# Streaming von Nachrichten an die UI

[English](../../../Development/Streaming_messages_to_UI.md)

## Zweck und aktuelles Verhalten

Lange Agenten-Anfragen bestehen oft aus vielen kurzen Tool-Aufrufen und Modell-Anfragen. Ohne
Zwischenausgaben kann die gesamte HTTP-Anfrage ein Inaktivitätslimit überschreiten, obwohl der
Agent weiterarbeitet. AIChat erhält deshalb Ausführungsfortschritt während der Verarbeitung.
Dies ist **UI-Streaming**, kein Streaming von LLM-Tokens oder Reasoning: Die Anbieter liefern
weiterhin vollständige JSON-Antworten, und der Agent arbeitet synchron in der PHP-Anfrage.

DeepChat 2.5.1 ersetzt die aktive Streaming-Nachricht mit `overwrite: true`.
Das Widget zeigt eine einzige temporäre Nachricht:

```text
Denkt nach - 18 Tool-Aufrufe abgeschlossen - 2m 34s

Ausgeführte Tools:
- ModelObjectInfo(test.App.ORDER)
- ReadOrder(123)
- ModelObjectInfo(test.App.ITEM)
```

Ein Tool erscheint beim Ausführungsbeginn. Wiederholte Namen bleiben einzelne Aufrufe.
Fehlgeschlagene Aufrufe werden gekennzeichnet; der Agent kann sich davon erholen und fortfahren.
Die Zusammenfassung zählt beendete Ausführungen einschließlich Fehlern und aktualisiert die
verstrichene Zeit lokal jede Sekunde.

Der aktuelle Batch bleibt während der nächsten Modell-Anfrage sichtbar. Der erste Tool-Aufruf
des nächsten Batches ersetzt ihn. Statusaktualisierungen und Heartbeats löschen ihn nicht.
Die endgültige Antwort ersetzt die gesamte temporäre Nachricht; es gibt keine wachsende Liste
aller Tools und keine künstliche Anzeigedauer. Zusätzliche Statusnachrichten der Antwort erscheinen
anschließend wie bisher.
Temporaerer Fortschritt erscheint einschliesslich Tool-Aufrufen in grauer 11px-Schrift,
getrennt vom normalen Chat, auch wenn Facade-Themes die freigegebenen Markdown-Parts ueberschreiben.
Endgueltige Antworten und Fehler verwenden wieder den normalen Nachrichtenstil.

Argumente werden vor der Kürzung maskiert: sensible Parameter-Datentypen und übliche
Zugangsdaten-Schlüssel (`password`, `secret`, `token`, `authorization`, `cookie`, `api_key`,
`credential`) einschließlich verschachtelter Werte. Die Vorschau zeigt kommaseparierte Werte
in empfangener Argumentreihenfolge, ohne Parameternamen der obersten Ebene oder aeussere Klammern.
Zeichenketten erscheinen direkt ohne zusaetzliche Anfuehrungszeichen oder Escape-Zeichen, sodass
JSON-/UXON-Text wie JSON aussieht. Andere Werte verwenden JSON-Notation; verschachtelte Objekte
behalten ihre Schluessel. Dies ist eine lesbare Zusammenfassung, keine ausfuehrbare Aufrufsyntax.
Jede Argumentvorschau ist auf 160 Zeichen
begrenzt. Die Heuristik erkennt nicht jedes Geheimnis in Freitext: Kennzeichnen Sie sensible
Tool-Parameter mit sensiblen Datentypen. Vorschauen werden als Inline-Code, nicht als HTML gerendert.

Temporärer Fortschritt wird weder als Agentenantwort gespeichert noch an das Modell zurückgesendet.
Gespeicherte Konversationen und Tool-Aufrufe bleiben maßgeblich. Beim Laden des Verlaufs wird die
temporäre Fortschrittsanzeige nicht wiederhergestellt.

## HTTP-API

Die bestehende Route und das Anfrageformat bleiben erhalten, einschließlich Multipart-Dateiuploads:

```http
POST /api/aichat/{agentSelector}/deepchat
Accept: text/event-stream
```

Ohne akzeptierten Medientyp `text/event-stream` liefert die Fassade weiterhin JSON.
Ein ausdrückliches `q=0` aktiviert Streaming nicht. `completions` und `history` bleiben unverändert.

Bei erfolgreicher Aushandlung gelten HTTP 200, `Content-Type: text/event-stream`,
`Cache-Control: private, no-store`, `Vary: Accept` und `X-Accel-Buffering: no`.
Authentifizierung sowie Agenten- und Anfrageprüfung erfolgen vor der verzögerten Ausführung.
Fehler vor Streaming-Beginn sind normale HTTP-Fehler; danach wird ein abschließendes `error`-Event gesendet.

Frames verwenden SSE-Syntax mit JSON:

```text
event: status
data: {"phase":"thinking","completedToolCalls":18,"elapsedSeconds":154}

event: temporary
data: {"kind":"tool_batch","calls":[{"name":"ReadOrder","argumentsPreview":"123","state":"running"}]}

: heartbeat

event: result
data: {"text":"Done","conversation":"0x...","additionalMessages":[],"effects":[]}

```

- `status` aktualisiert die Zusammenfassung; `phase` ist `thinking` oder `tools`.
- `temporary` ersetzt den Tool-Batch. Zustände: `running`, `completed`, `failed`.
- Heartbeat-Kommentare halten die Verbindung offen, ohne angezeigt zu werden.
- `result` enthält die bisherige endgültige Antwort mit Konversations-ID und Aktualisierungseffekten.
- `error` enthält den bisherigen Benutzerfehler, die Protokoll-ID, die verfügbare Konversations-ID
  und beobachtete Aktualisierungseffekte. Der Fehlertext ersetzt die Fortschrittsnachricht.

Es muss genau ein abschließendes Ergebnis/Fehler-Event geben. Verbindungsabbruch oder EOF ohne
Abschluss werden als Unterbrechung gemeldet. Das Widget sendet eine Anfrage niemals automatisch
erneut: Tools könnten bereits Daten geändert haben.

## Ausführung und Transport

`AiChatFacade` liefert einen `StreamingResponseBody`, bevor der Agent beginnt. Ein PHP-Fiber
pausiert gewöhnlichen synchronen Agentencode an Fortschrittsereignissen. Ein Leseaufruf gibt
den Frame zurück, **ohne bereits die nächste blockierende Operation auszuführen**. Der normale
HTTP-Emitter schreibt ihn; der nächste Leseaufruf flusht ihn vor dem Fortsetzen. Dies vermeidet
das Vorauslesen von Cores `IteratorStream`. Fibers sind keine Hintergrundprozesse und machen
beliebige Tools nicht asynchron.

Ausführungshooks:

Die Fassade leitet Aktivitaeten an `ToolCallObserver` weiter. Dieser verfolgt den aktuellen Batch
und erstellt maskierte UI-Snapshots, ohne die Tool-Ausfuehrung zu steuern.

- Cores `OnBeforeQueryEvent`, auf `AiQueryInterface` gefiltert, aktualisiert den Denkstatus
  für jeden AI-Connector, einschließlich Tool Tester und Dry-Run-Verbindungen.
- `OnAiQueryResponseReceivedEvent` entsteht in `GenericAssistant` einmal pro empfangener Query-Antwort:
  erste Antwort, weitere Tool-Runden und abschliessende Antwort ohne Tools. `getQuery()` liefert
  die zurueckgegebene Query mit Antwort, `getPrompt()` die zugehoerige Anfrage. Das Event erfolgt
  vor Antwortspeicherung oder Tool-Ausfuehrung, nicht als Bestaetigung einer gespeicherten Nachricht.
  Bei Anfragefehlern entsteht es nicht. Der Versand erzwingt kein Parsen der Nachricht;
  beim Zugriff durch Listener oder Agent kann das Parsen weiterhin fehlschlagen. Die UI erkennt Batch-Grenzen mit
  `hasToolCalls()` und `getToolCalls()`, ohne Anbieter-JSON erneut zu parsen. Antworten ohne Tools
  loeschen den angezeigten Batch nicht. Andere Listener koennen Antworten, Verbrauch oder Warnungen auswerten.
- `OnBeforeAiToolCallEvent` erwartet `($tool, $call, $task = null)`.
  `OnAiToolCallEvent` erwartet `($tool, $call, $result, $task = null, $durationMs = null, $exception = null)`.
  Beide erfordern die aufgeloeste Tool-Instanz und den gespeicherten Aufruf; der Task bleibt optional.
  Beide bieten `getTool()`, `getCall()` und `getTask()`, sodass Listener das Tool nicht nachschlagen muessen.
  Eigene Event-Erzeuger muessen auf diese Signaturen umgestellt werden und duerfen keinen null-Aufruf uebergeben.
  Call-IDs statt Namen ordnen Beginn und Ende im aktuellen Batch zu.
- `OnAiRequestWaitEvent` meldet das Warten auf den Anbieter. Ein Streaming-Listener liefert
  einen Heartbeat-Callback; ohne ihn verwendet der Connector den bisherigen synchronen Transport.

Für Streaming-Anfragen verarbeitet `OpenAiConnector` (auch von `ClaudeConnector` geerbt) einen
Guzzle-cURL-Multi-Handler mit begrenzten Warteintervallen und Heartbeats alle zehn Sekunden.
Der Callback läuft außerhalb nativer cURL-Callbacks, damit der Fiber sicher pausieren kann.
Anfragevorgaben und das verbleibende Zeitbudget bleiben erhalten. Streaming verwendet cURL;
benutzerdefinierte Nicht-cURL-Handler werden nicht verwendet. Die PHP-cURL-Erweiterung ist erforderlich.

Listener werden in `finally` entfernt. Die bestehende Effekterfassung bleibt aktiv;
Aktualisierungseffekte werden nur für das abschließende Payload angewendet.

Schließen oder Abtrennen des serverseitigen Response-Bodys beendet einen pausierten Fiber, entfernt
seine Listener und storniert eine laufende Anbieter-Anfrage über deren Aufräumblock. Die Stornierung
wird nicht als behebbarer Tool-Fehler behandelt: Kein nächster Tool- oder Modell-Aufruf beginnt.
Dies ist kooperatives Aufräumen, kein Rollback und keine Garantie einer sofortigen Erkennung jedes
Browser-Verbindungsabbruchs.

Ein eigener DeepChat-Handler liest SSE unabhängig von HTTP-Chunk- und UTF-8-Grenzen, wandelt
Fortschritt in vollständige Ersatznachrichten um und erhält Konversations-/Fehlermetadaten.
DeepChat verwaltet Nachricht und Senden/Stoppen. **Stop schließt den Browserstream, garantiert
aber keine dauerhafte serverseitige Stornierung.** Tool-Schreibvorgänge werden nicht zurückgerollt.

## Bereitstellung und Validierung

PHP-/Server-/Proxy-Pufferung und Komprimierung müssen für die Route deaktiviert sein.
Die Fassade entfernt PHP-Ausgabepuffer und deaktiviert PHP-Komprimierung; auch Zwischenstellen
müssen Frames unmittelbar ausliefern. Absolute Anfragezeitlimits müssen das Agenten-Zeitbudget
übersteigen. Heartbeats beheben Inaktivitätslimits, keine absoluten Laufzeitgrenzen.

`max_thinking_time_seconds` und das bisherige Timeout-/Fortsetzen-Verhalten bleiben erhalten.
Während einer einzelnen langen blockierenden Tool-Ausführung, Prompt-Vorbereitung oder eines
anderen nicht unterstützten Connectors können keine Heartbeats gesendet werden. Diese Version
zielt auf viele kurze Tools und Anbieter-Wartezeiten, nicht auf unabhängige Hintergrundausführung.

Validieren Sie einen Lauf über drei Minuten, ersten Frame vor Agentenbeginn, begrenzte Abstände
bei stillen Anbieter-Wartezeiten, wiederholte Namen, Batch-Erhalt/-Austausch, Uploads, Fehler,
Konversations-IDs und Effekte. Prüfen Sie die echte Bereitstellung auf Pufferung und absolute Timeouts.

Die generische Chat-Seite lässt sich ohne LLM testen: **Tool Tester** wählen und beispielsweise
`ModelComponentInfoTool('object', 'exface.Core.DUMMY')` ausführen. Mehrere lesende Aufrufe in
einem Prompt prüfen den inkrementellen Batch und wiederholte Namen. Ein zweiter Prompt muss
Konversation und vorherige Antwort erhalten.

Gezielte automatisierte Prüfungen:

```powershell
phpunit --configuration phpunit.xml.dist --testsuite unit --filter AiChatStreamingTest
node --test Tests\Unit\AIChatStreaming.test.mjs
node --test Tests\Integration\AIChatStreamingHttp.test.mjs
```

Die HTTP-Prüfung verwendet isolierte lokale PHP-/Anbieter-Server und dauert über drei Minuten.
Sie prüft echten Response-Emitter und Connector-Heartbeats, nicht produktive Autorisierung oder
ein gespeichertes Agentenmodell.

## Zukünftige Optionen

### Lesbares Reasoning und gestreamte Antworten

Siehe [Reasoning-Roadmap](../Roadmap/Outlook.md#reasoning). Lesbare Zusammenfassungen oder
Thinking-Text eines Anbieters können die temporäre Nachricht wie ein Tool-Batch ersetzen.
Status und Heartbeats bleiben getrennt. Native signierte/verschlüsselte Fortsetzungsdaten bleiben
undurchsichtige Adapterdaten, kein Benutzer-Reasoning und kein normaler Transkripttext.

Nötig sind anbieterspezifische Stream-Parser, Einstellungen, Sammlung partieller Texte,
Tool-Argumente und Nutzungsdaten sowie Speicherung lesbaren Reasonings. Tools erst ausführen,
wenn Argumente vollständig sind. DeepChat kann Deltas anhängen oder Snapshots ersetzen;
der aktuelle Transport implementiert diese Anbieterfunktionen noch nicht.

### Fragen und Bestätigungen

Fragen können denselben temporären Bereich mit Formularen oder Schaltflächen verwenden.
Interaktion braucht jedoch gespeicherte Pause-/Fortsetzen-Zustände und wartende Tool-Aufrufe,
siehe [Fragen-Roadmap](../Roadmap/Outlook.md#fragen-und-bestätigungen).
Eine PHP-Anfrage unbegrenzt auf eine Person warten zu lassen ist nicht vorgesehen.

### Unabhängige Ausführung und Wiederverbindung

Worker oder Queue entkoppeln den Agenten von der Browserverbindung und ermöglichen Heartbeats
während beliebiger blockierender Tools. Eine gespeicherte Run-ID, autorisierte Ergebnisabfrage
und idempotente Übermittlung erlauben Wiederverbindung ohne erneute Schreibvorgänge.
Dies ist eine separate Änderung des Ausführungslebenszyklus, keine Voraussetzung für Reasoning-Streaming.
