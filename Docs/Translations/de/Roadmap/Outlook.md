# Ausblick

[English](../../../Roadmap/Outlook.md)

Diese Funktionen sind noch nicht eingeplant. Die Skizzen prüfen, ob die gewählten Strukturen
zukünftige Erweiterungen ohne Verletzung ihrer Regeln unterstützen.

## Zusammenfassungen von Konversationen

Nach längerer Unterhaltung kann der Verlauf zu einer Zusammenfassung verdichtet werden,
die ältere Nachrichten im Modellkontext ersetzt.

- Neuer Nachrichtentyp `SUMMARY`, eine Instruktionsnachricht (`isInstructions()`). Adapter senden
  ihn ohne Änderungen wie einen Systemprompt.
- Agent oder Compaction-Skill erstellt ihn über die Konversation, beispielsweise
  `saveSummary(string $text, AiMessageInterface $lastCoveredMessage)`.
- Ein Subtyp gibt den abgedeckten Bereich an:

```php
interface AiSummaryMessageInterface extends AiMessageInterface
{
    /** Sequenznummer der letzten durch die Zusammenfassung ersetzten Nachricht */
    public function getCoversUntilSequenceNumber() : int;
}
```

- `getMessagesActive()` lässt abgedeckte Nachrichten aus. `getMessages()` behält sie;
  Designer sehen Verlauf und Zusammenfassung.
- Adapterdaten abgedeckter Nachrichten können entfernt werden.

Offen ist, ob die Zusammenfassung den ursprünglichen Systemprompt ersetzt oder ergänzt.
Erhaltene Instruktionen bleiben unverändert; Ersetzen hält den Kontext kleiner.

## Reasoning

Reasoning-Modelle bieten zwei getrennt zu behandelnde Arten von Daten:

| Art | Beispiel | Zweck | Ablage |
|---|---|---|---|
| Lesbares Reasoning | OpenAI-Zusammenfassungen, Claude-Thinking-Text | Erklärung für Menschen | Chat und Konversationsprotokoll |
| Native Fortsetzungsdaten | Verschlüsselte Reasoning-Items, signierte Thinking-Blöcke | Bessere Fortsetzung mit demselben Modell | Optionale Adapterdaten |

Die meisten APIs liefern nur Zusammenfassungen oder verschlüsselte Formen des eigentlichen
Reasonings. Lesbares Reasoning ist daher immer eine Annäherung.

Reasoning im `AiChat`-Widget anzuzeigen, **ohne es als Modellkontext zu senden**, ist der richtige
Ansatz. Es ist weder eine Benutzer- noch eine Modellnachricht; Wiedergabe an andere Modelle würde
den Kontext mit unnötigen Informationen belasten.

Es sollte trotzdem als Designer-Nachricht gespeichert werden:

- Designer brauchen es zur Verbesserung von Instruktionen und Tools.
- Ohne Speicherung verschwindet es beim Neuladen.
- Ein neuer Typ `REASONING` hat alle Kontextrollen-Methoden auf `false`, wird gespeichert und
  Designern gezeigt, aber niemals an ein LLM gesendet. Adapter brauchen dafür keine Änderungen.

Skizze:

- Generische Einstellung für Reasoning-Aufwand, beispielsweise `AiReasoningEffortDataType`
  (`NONE`, `LOW`, `MEDIUM`, `HIGH`), am Agenten/Connector und auf der Query. Adapter übersetzen
  sie; APIs ohne Unterstützung ignorieren sie und melden eine Query-Warnung.
- Antwortadapter geben lesbaren Text über die Query aus, beispielsweise `getReasoningText()`,
  und behalten native Fortsetzungsdaten als Adapterdaten der Antwortnachricht.
- `saveResponse()` / `saveToolCalls()` speichern eine `REASONING`-Nachricht vor der Antwort.
- `AiResponse` liefert das Reasoning des aktuellen Turns. AIChat zeigt einen aufklappbaren
  Thinking-Bereich oberhalb der Antwort, auch nach dem Neuladen.
- [UI-Fortschrittsstreaming](../Development/Streaming_messages_to_UI.md) unterstützt bereits
  ersetzbare Tool-Batches und Heartbeats. Live-Reasoning benötigt zusätzlich Anbieter-Streaming,
  das noch nicht implementiert ist. Der UI-Transport kann wiederverwendet werden.
- Berechtigungen und Aufbewahrung gelten wie für andere Nachrichteninhalte.

## Fragen und Bestätigungen

Agenten sollen Benutzer nach Entscheidungen oder Erlaubnis fragen können, beispielsweise vor
Schreibvorgängen.

### Verhalten in Coding-Assistenten

Beide Fälle sind Tool-Aufrufe:

- **Fragen:** Ein Tool wie `ask_user` liefert Text und Formularbeschreibung. Die UI wartet auf
  eine Antwort, die als Tool-Ergebnis zurückgegeben wird.
- **Bestätigungen:** Ein normaler Tool-Aufruf wird vor Ausführung nach einer Richtlinie geprüft.
  Der Benutzer erlaubt oder verweigert ihn; das Modell erhält das Ergebnis.

Die LLM-API sieht nur einen Tool-Aufruf und dessen Ergebnis.

### Einordnung in unser Modell

Fragen werden durch Tools behandelt, aber als besondere Nachrichten gespeichert.
Designer sehen jede Frage und Antwort separat.

- Ein eingebautes `AskUserTool` bekommt Frage und Formularoptionen; sein Ergebnis ist die Antwort.
- `requires_confirmation` fordert vor der Tool-Ausführung Zustimmung an. Ablehnung ergibt
  einen fehlgeschlagenen Tool-Aufruf mit dem Ergebnis „vom Benutzer abgelehnt“.

| Nachrichtentyp | Kontextrolle | Inhalt |
|---|---|---|
| `QUESTION` | Ausgabe | Frage und Benutzerantwort als Tool-Ergebnis |
| `CONFIRMATION` | Nur Designer | Erlaubnisanfrage und Benutzerentscheidung |

Fragen sind ein Subtyp der Tool-Nachricht; Adapter bleiben unverändert:

```php
interface AiQuestionMessageInterface extends AiToolCallMessageInterface
{
    public function getQuestion() : string;
    public function isAnswered() : bool;
    public function getAnswer() : ?string;
}
```

Beim Speichern wird ein Batch aufgeteilt: gewöhnliche Tools in `TOOL`, jede Frage in `QUESTION`.
Adapter senden aufeinanderfolgende Assistant-Tool-Turns mit passenden Ergebnissen.
Adapterdaten der ursprünglichen Antwort passen nicht mehr und werden bewusst ignoriert.

Eine Bestätigung ist kein LLM-Tool-Aufruf. Die Designer-Nachricht dokumentiert die Erlaubnis;
das eigentliche Tool bleibt mit Ergebnis oder Ablehnung in seiner `TOOL`-Nachricht.

### Warten auf den Benutzer

Neu ist das Warten über mehrere Anfragen. Heute läuft die Tool-Schleife in einer PHP-Anfrage.
Fragen oder Bestätigungen müssen die Ausführung pausieren:

1. Batch und Fragen/Bestätigungen speichern, übrige Tools ausführen und Ergebnisse behalten.
2. Wartende Aufrufe erhalten etwa `AiToolCallStateDataType::WAITING_FOR_USER`: bewusst pausiert,
   nicht wie `IN_PROGRESS` versehentlich unterbrochen.
3. `AiResponse` meldet den Wartezustand und liefert Frage/Bestätigung an ein UI-Formular.
4. Die Antwort startet eine neue Anfrage, speichert das Ergebnis und setzt mit
   `getMessagesActive()` fort.

Regeln:

- Während des Wartens gibt es keine LLM-Anfrage für diese Konversation. Eine neue Nachricht
  beantwortet die Frage oder storniert sie ausdrücklich.
- Passende Adapterdaten bleiben bei gleichem Adapter und unveränderten Nachrichten nutzbar;
  andernfalls werden sie ignoriert.
- Adapter benötigen keine Änderungen.

Dies entspricht auf Konversationsebene dem geplanten `human_gate`-Knoten agentischer Workflows.
