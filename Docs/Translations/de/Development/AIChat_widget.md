# AIChat-Widget

[English](../../../Development/AIChat_widget.md)

Mit dem Widget `AIChat` können Benutzer direkt auf einer Seite oder in einem Dialog mit einem KI-Agenten chatten. Das Widget basiert auf Deep Chat und verwendet Markian zur Darstellung von Markdown. Benutzernachrichten erscheinen in Sprechblasen, Antworten des Agenten als normaler Text.

Lange Anfragen verwenden [gestreamte UI-Nachrichten](Streaming_messages_to_UI.md): Eine temporäre
Zusammenfassung und der aktuelle Tool-Batch werden durch den nächsten Batch oder die endgültige
Antwort ersetzt. Heartbeats halten die Verbindung während Anbieter-Wartezeiten aktiv, ohne
Transkriptnachrichten hinzuzufügen. LLM-Reasoning wird noch nicht gestreamt.

Mit `intro_message` zeigen Sie zu Beginn jeder neuen Unterhaltung Markdown als einfaches Blockzitat ohne Hinweis-Titel an.

Die Kopierbuttons an Codeblöcken werden vom Markian Viewer bereitgestellt; der Chat fügt keine eigenen Buttons hinzu.

## Integration in Fassaden

Ein mit `attribute_alias` gebundenes Attribut liefert Kontext für Prompts; der Chat bearbeitet es nicht. Auch bei einem nicht editierbaren Kontextattribut können Nachrichten gesendet werden. Setzen Sie `disabled: true` oder `readonly: true` am `AIChat`-Widget, um den Chat auszugrauen und das Senden zu verhindern. Wenn Sie einen Container ausdrücklich deaktivieren, werden auch seine untergeordneten Widgets deaktiviert, einschließlich AIChat.

Das Widget basiert auf `InputCustom` und enthält keine fassadenspezifischen Bedienelemente. Die Fassade rendert die Symbolleiste mit ihren Standard-Buttons.

## Automatische Datenaktualisierung

Wenn ein Werkzeug lokale DataSheet-Daten erstellt, aktualisiert oder löscht, sendet der Chat beim
Eintreffen der Antwort einmal das Standardereignis `actionperformed`. Bestehende Aktualisierungs-
Listener laden Widgets neu, die diese Objekte oder betroffene verknüpfte Objekte verwenden.
Die Einstellungen zur automatischen Aktualisierung und der bestehende Schutz ungespeicherter
Änderungen gelten weiterhin; der Agent behandelt ausstehende UI-Änderungen nicht als gespeichert.

Beide Antwortformate enthalten ein Array `effects`, zum Beispiel
`[{"name":"","effected_object":"my.App.ORDER","handles_changes":false}]`. Der Name ist immer
enthalten, auch wenn er leer ist. Das Widget ergänzt seine Seiten-
und Widget-Kennung sowie leere Arrays `refresh_widgets`, `refresh_not_widgets` und `reset_widgets`.
Ein `action_alias` ist nicht enthalten.

Die Fassade erstellt für die erfassten Objekte `MetaObjectEffect`-Instanzen aus Core und verwendet
deren Ausgabe von `exportUxonObject()`. Objekt- und Aktionseffekte teilen diese Serialisierung; der
Chat pflegt keine eigene Kopie des Effektschemas. Objekteffekte benötigen keine Aktionsinstanz.

Objekte werden über alle Werkzeugaufrufe hinweg dedupliziert, einschließlich verschachtelter Aufrufe
und Schreibvorgänge aus Behaviors. Das Speichern der Unterhaltung außerhalb von Werkzeugaufrufen
und reine Lesevorgänge lösen keine Aktualisierung aus. Beobachtete Schreibvorgänge erzeugen auch
dann Effekte, wenn ein späteres Werkzeug oder die abschließende Antwort fehlschlägt.
Transaktions-Rollbacks werden nicht verfolgt; dadurch ist eine unnötige Aktualisierung möglich.
Remote-Schreibvorgänge ohne lokale DataSheets können nicht erkannt werden. Fehler beim Tracking
und beim Auslösen des Ereignisses werden protokolliert und verhindern nicht die Anzeige der Antwort.

Die Fassade startet den `CrudCounter` aus Core über `OnBeforeAiToolCallEvent` und stoppt ihn über
`OnAiToolCallEvent`, jeweils mit hoch priorisierten Listenern. Das Nachher-Ereignis wird auch dann
ausgelöst, wenn ein Vorher-Listener oder das Werkzeug eine Ausnahme wirft. `getException()` liefert
die abgefangene Ausführungsausnahme; `isError()` ist auch bei fehlgeschlagenen Ergebnissen ohne
geworfene Ausnahme wahr. Ergebnis und gemessene Dauer bleiben im Fehlerfall verfügbar. Unbekannte
Werkzeuge und ungültige Argumente werden vor beiden Ereignissen abgewiesen und öffnen oder schließen
deshalb keinen Tracking-Bereich.

Das Aufräumen erfolgt unabhängig von `isError()`, da fehlgeschlagene Werkzeuge bereits Daten
geschrieben haben können. Nur der äußerste verschachtelte Werkzeugaufruf startet und stoppt den
Zähler; `finally` am Anfrageende dient als letzte Absicherung. Der normale Ereignisversand endet,
sobald ein Listener eine Ausnahme wirft. Ein früher ausgeführter, fehlerhafter Listener kann das
Tracking deshalb bis zum Anfrageende verlängern und eine zusätzliche Aktualisierung verursachen.

## Symbolleiste

Standardmäßig zeigt die Symbolleiste **Neuer Chat**, **Chat laden**, **Bewerten** und **Titel bearbeiten**. Ein neuer Chat leert den aktuellen Chat, löscht aber nicht die gespeicherte Unterhaltung. Sobald die Unterhaltung gespeichert wurde, lässt sich ihr Titel über **Titel bearbeiten** in einem kompakten Dialog ändern und ihr Feedback über **Bewerten** bearbeiten. Die Chatauswahl und der Objekteditor für KI-Unterhaltungen verwenden denselben gespeicherten Titel.

Mit `allow_to_start_new_conversation`, `allow_to_continue_conversation`, `allow_to_rate_conversation` oder `allow_to_rename_conversation` auf `false` lässt sich der jeweilige Button ausblenden. Über `toolbars` lassen sich weitere Standard-Buttons hinzufügen.

Die Beschriftungen und Tooltips der integrierten Buttons in der Symbolleiste und in der Unterhaltungsauswahl folgen der Sitzungssprache. GenAI liefert deutsche und englische Übersetzungen mit.

In PHP liefern `getButtonToStartNewConversation()`, `getButtonToContinueConversation()`, `getButtonToRateConversation()` und `getButtonToRenameConversation()` dieselben Button-Instanzen, die auch die Symbolleiste verwendet. Der Aufruf eines Getters fügt den Button nicht zur Symbolleiste hinzu; dafür gelten weiterhin die UXON-Einstellungen.

## Eine gespeicherte Unterhaltung fortsetzen

Erreicht ein Agent sein konfiguriertes [Denkzeit-Limit](../AI/Agents/index.md#maximale-denkzeit),
zeigt der Chat eine übersetzte Timeout-Meldung mit der Aufforderung, **`continue`** einzugeben.
Die Timeout-Antwort enthält auch beim ersten Prompt die gespeicherte Konversations-UID.
Das Widget übernimmt UIDs aus Fehlerantworten ebenso wie aus erfolgreichen Antworten, damit
die nächste Nachricht in derselben Unterhaltung bleibt.

**Chat laden** zeigt Ihre gespeicherten Unterhaltungen mit dem ausgewählten Agenten in einer responsiven Tabelle mit Seitennavigation. Die Tabelle zeigt Startzeit, Titel und Nachrichtenanzahl, neueste Chats zuerst. Sie können nach Titel oder Datumsbereich filtern. Wählen Sie eine Zeile aus und klicken Sie auf **Chat laden**, um den Verlauf zu laden. Die Auswahl schließt sich sofort und der Chat zeigt während des Ladens eine Ladeanzeige. Unterhaltungen mit einer anderen Agentenversion werden angezeigt, können aber nicht fortgesetzt werden. Schlägt das Laden fehl, zeigt der Chat einen Fehler an. Wählen Sie dann eine Unterhaltung aus oder starten Sie eine neue, um wieder Nachrichten zu senden.

Die Unterhaltungsauswahl benötigt eine Core-Version, die feste `ReadData`-Filter unterstützt.

Wählen Sie auf der globalen Chat-Seite eine Agentenversion aus und klicken Sie auf eine Ihrer gespeicherten Unterhaltungen. Solange der Chat auf eine Antwort wartet oder sie noch empfängt, bleibt die laufende Unterhaltung geöffnet. Wählen Sie die gespeicherte Unterhaltung nach Ende der Antwort erneut aus, um sie zu laden. Die bereits angezeigte Unterhaltung wird nicht erneut geladen. Nach dem Laden setzt Ihre nächste Nachricht die gespeicherte Unterhaltung fort.

Rufen Sie in JavaScript `chat.setConversationId(uid)` am `deep-chat`-Element des Widgets auf oder weisen Sie `chat.conversationId = uid` zu, um denselben Ladevorgang zu starten. Beim Lesen liefert `chat.conversationId` die aktive Unterhaltungs-ID. Eine gespeicherte Unterhaltung wird erst aktiv, wenn ihr Verlauf geladen ist. Mit `chat.startNewConversation()` leeren Sie den Chat.

`GET /api/aichat/{agentSelector}/history?conversation={uid}` gibt die gespeicherten Texte von Benutzer und Assistent in der ursprünglichen Reihenfolge als Deep-Chat-Verlauf zurück (`role` ist `user` oder `ai`, der Text steht in `text`). Die Route erfordert eine Anmeldung und prüft den Eigentümer sowie die durch den Agenten-Selektor bestimmte Version. Sie gibt den genauen Selektor in `X-AiChat-Agent` zurück, damit das Widget diese Version für weitere Nachrichten verwendet. Die Route sendet keinen Prompt und ändert die Unterhaltung nicht. Anhänge, Anweisungen, Werkzeugaktivitäten und Diagnosen sind nicht enthalten.
