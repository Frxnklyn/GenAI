# Kommunikation mit einem LLM

[English](../../../Development/Conversation_with_an_LLM.md)

Diese kurze Übersicht erläutert Entwicklern, wie ein Agent mit einem LLM kommuniziert,
welche Klassen beteiligt sind und wofür sie verantwortlich sind. Details stehen unter
[KI-Agenten](../AI/Agents/index.md) und [Konversationen](../AI/Conversations/index.md).

## Transparenz zuerst

App-Designer sind keine Programmierer, müssen aber verstehen können, **warum** ein Agent so
gehandelt hat. Das Konversationsprotokoll liefert die Grundlagen zur Verbesserung:

- Systemprompt, Benutzerprompts, Antworten, Tool-Aufrufe/-Ergebnisse, Warnungen und Fehler
  werden als Konversationsnachrichten gespeichert.
- `toMarkdown()` macht jede Nachricht für Designer lesbar.
- API-spezifische Formate dürfen nicht verbergen, was das Modell gesehen und geantwortet hat.

Prüfen Sie bei jeder Erweiterung, ob Designer den Ablauf im Protokoll erkennen können.
Falls nicht, machen Sie ihn als Nachricht oder Warnung sichtbar.

## Konversationen, Queries und APIs

Eine **Konversation** ist der gespeicherte Verlauf zwischen Benutzer oder anderem Agenten und
einer Agentenversion. Sie kann viele LLM-Anfragen umfassen.

Eine **Query** ist eine einzelne Anfrage: Der Agent wählt aktive Nachrichten, ergänzt Tools,
Antwortschema, Temperatur usw. und sendet sie. Jede Fortsetzung nach Tools erhält eine neue Query.

**API-Adapter** übersetzen generische Nachrichten für eine bestimmte API, etwa OpenAI Responses,
OpenAI Completions oder Claude Messages. Der Connector wählt die Adapter.

**Generische Nachrichten müssen zur Fortsetzung ausreichen.** So bleibt die Konversation
fortsetzbar, wenn ein Administrator den Agenten auf eine andere LLM-API umstellt.

## Ablauf

Nachrichten laufen immer **durch die Konversation**; der Agent hält keine eigenen Kontextkopien.

```mermaid
sequenceDiagram
    participant Agent
    participant Conversation as AiConversation
    participant Query as AiQuery
    participant Req as Request-Adapter
    participant Res as Response-Adapter
    participant LLM
    Agent->>Conversation: saveUserPrompt(text, files)
    Agent->>Conversation: getMessagesActive()
    Conversation-->>Agent: AiMessageInterface[]
    Agent->>Query: Nachrichten + Tools, Schema, Temperatur
    Query->>Req: buildBody(query)
    Req->>LLM: Native Anfrage
    LLM-->>Res: Native Antwort
    Res-->>Query: Generische Antwortnachricht
    Query-->>Agent: getResponseMessage(), Stopgrund, Nutzung
    Agent->>Conversation: saveResponse(query) / saveToolCalls(message, query)
    Note over Agent,Conversation: Tools ausführen, saveToolResults(), neue Query aus getMessagesActive()
```

1. Benutzerprompt speichern.
2. Aktive Nachrichten als Modellkontext auswählen und Query erstellen.
3. Request-Adapter baut die native Anfrage.
4. Response-Adapter liefert generische Nachricht, Stopgrund und Nutzung.
5. Antwort speichern; angeforderte Tools ausführen und Ergebnisse speichern.
   Neue Queries folgen, bis eine endgültige Antwort vorliegt.

## Verantwortlichkeiten

| Klasse | Verantwortlich für | Darf nicht kennen |
|---|---|---|
| `AiConversation` | Einzige Speicher-/Ladestelle für Nachrichten, Anhänge, Tool-Details, Adapterdaten und Altverläufe; aktiver Kontext, Identität, Reihenfolge, Autorisierung | API-Formate |
| `AiMessageInterface` und Subtypen | Anbieterunabhängige Nachricht, Kontextrolle, Text, Anhänge, Tools und Ergebnisse | Datenbankzeilen, APIs |
| Agent, etwa `GenericAssistant` | Orchestrierung, Speichern über Konversation, Queries und Tools | API- und Speicherformate |
| `AiQuery` | Ein Austausch: Nachrichten, Einstellungen, Antwort, Stopgrund, Nutzung und Warnungen | Persistenz |
| `HttpRequestAdapterInterface` | Native Anfrage aus Query-Nachrichten und Einstellungen | Persistenz, andere APIs |
| `HttpResponseAdapterInterface` | Generische Antwort, Stopgrund und Nutzung | Persistenz, andere APIs |
| `AiMessageSerializer` | Interner Helfer von `AiConversation` für `DATA` und Altformate | APIs |
| `ConversationApiAdapterTrait` | Gemeinsame Helfer: Kontextrollen-Gruppierung, sichere Call-IDs, Tool-Text | API-Kennungen, Persistenz |

## Nachrichten und Kontextrollen

Adapter betrachten Kontextrollen statt Nachrichtentypen:

| Rolle | Methode | Nachrichtentypen | An das LLM gesendet als |
|---|---|---|---|
| Instruktionen | `isInstructions()` | `SYSTEM` | System-/Developer-Instruktionen |
| Eingabe | `isInput()` | `USER` | Benutzernachricht |
| Ausgabe | `isOutput()` | `ASSISTANT`, `TOOL` | Assistant-Nachricht mit Tools/Ergebnissen |
| Nur Designer | Alle `false` | `WARNING`, `ERROR` | Nicht gesendet, nur Protokoll |

- `getText()` liefert immer Text für den **Modellkontext**, bei strukturierten Antworten JSON-Text.
- `toMarkdown()` liefert die **Designeransicht**.

Tool-Nachrichten implementieren `AiToolCallMessageInterface` mit geordneten `getCalls()` und
`getToolResults()`.

## Erweiterungen

- **Neue API:** Request-/Response-Adapter implementieren, im Connector wählen und Nachrichten
  über `AiFactory::createMessage()` oder `createToolCallMessage()` erstellen. Nicht unterstützte
  Anhänge werden beispielsweise zu Texthinweisen mit Query-Warnung.
- **Neuer Nachrichtentyp:** Konstante/Beschriftung in `AiMessageTypeDataType` und passende
  Kontextrolle hinzufügen. Adapter bleiben unverändert; lesbares `toMarkdown()` bereitstellen.
- **API-spezifische Extras:** Optionale undurchsichtige Adapterdaten an Antwortnachrichten.
  Nur der passende Adapter liest sie; jede Anfrage muss auch ohne sie funktionieren.
