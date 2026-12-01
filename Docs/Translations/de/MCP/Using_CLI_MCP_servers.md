# CLI-MCP-Server verwenden

[English](../../../MCP/Using_CLI_MCP_servers.md)

Der Client startet und beendet den Server als PHP-Prozess. Jeder Prozess bedient einen
Power-UI-Endpoint über Standardeingabe und -ausgabe (stdio). Eine MCP-URL oder ein eigener
Webserver ist nicht nötig.

## Endpoint in Power UI einrichten

1. Öffnen Sie unter **Administration → AI** die Seite **MCP Servers** und erstellen Sie
   einen Server mit einer aktivierten Version.
2. Verwenden Sie den Prototyp `McpServer` (`axenox/genai/AI/Agents/McpServer.php`). Lassen Sie
   die Modellverbindung leer; der Endpoint ruft kein LLM auf.
3. Konfigurieren Sie `tools` in `CONFIG_UXON` der Version, weisen Sie ihr Skills zu oder
   kombinieren Sie beides.
4. Notieren Sie den vollständigen Alias, etwa `axenox.GenAI.ide_mcp_server`. Verwenden Sie
   in der Client-Konfiguration diesen Alias statt des Anzeigenamens.

Beispiel für eine schreibgeschützte Modellsuche:

```json
{
  "tools": {
    "SearchModelComponents": {
      "alias": "axenox.GenAI.ModelSearchTool",
      "description": "Searches model components and their usages."
    }
  }
}
```

Skills stellen ihre direkten und verschachtelten Tools bereit, nicht jedoch ihre Anweisungen
oder Concepts. Direkt konfigurierte Tools haben bei gleichen Namen Vorrang. Hinweise für alle
Tools können Sie als Markdown im Feld **Instructions** der Version hinterlegen. Die Clients
erhalten den Text unverändert, ohne Platzhalterauflösung, und entscheiden, wie sie ihn verwenden.

## Startbefehl vorbereiten

Führen Sie `php -v` auf dem Host aus, auf dem der MCP-Prozess laufen soll. GenAI benötigt PHP
8.2 oder neuer und verwendet `mcp/sdk` 0.10.x. Falls der Client `php` nicht findet, geben Sie
den absoluten Pfad zum Programm an (`php.exe` unter Windows).

Verwenden Sie den absoluten Pfad zu `vendor/bin/mcp` in Ihrer ExFace-Installation. Fehlt der
Composer-Launcher in einem GenAI-Quellcode-Checkout, verwenden Sie stattdessen
`vendor/axenox/genai/bin/mcp`. Das Arbeitsverzeichnis ist das Stammverzeichnis der
ExFace-Installation, nicht unbedingt das IDE-Projektverzeichnis. Bei Remote-Sitzungen oder
Containern müssen PHP und die Pfade dort verfügbar sein, wo der Client den Server startet.
Workbench authentifiziert den Betriebssystembenutzer, unter dem PHP läuft.

## Visual Studio Code

> **Hinweis:** Verwenden Sie in VS Code Copilot Chat den Modus **Agent**, um diese MCP-Tools
> aufzurufen. Im Modus **Ask** können sie nicht aufgerufen werden, auch wenn ein Verweis
> wie `#ToolName` im Prompt erscheint.

Für das Sitzungsziel **Copilot** öffnen Sie unter Windows `%USERPROFILE%\.copilot\mcp-config.json`
oder unter macOS/Linux `~/.copilot/mcp-config.json`. Falls `COPILOT_HOME` gesetzt ist, verwenden
Sie `mcp-config.json` in diesem Verzeichnis. Fügen Sie `WorkbenchMCP` unter `mcpServers` hinzu,
ohne bestehende Einträge zu ersetzen. Passen Sie die Pfade und den Endpoint-Selektor an.

```json
{
  "mcpServers": {
    "WorkbenchMCP": {
      "type": "stdio",
      "command": "php",
      "args": [
        "C:\\wamp\\www\\exface\\exface\\vendor\\bin\\mcp",
        "axenox.GenAI.ide_mcp_server"
      ],
      "cwd": "C:\\wamp\\www\\exface\\exface",
      "tools": ["*"]
    }
  }
}
```

- `WorkbenchMCP` ist die Server-ID im Client. Power-UI-Endpoints werden nicht automatisch
  erkannt. Für einen weiteren Endpoint kopieren Sie den Eintrag, vergeben eine eindeutige ID
  und ersetzen das zweite Argument durch den vollständigen Alias des neuen Endpoints.
- Um eine bestimmte aktivierte Version zu verwenden, hängen Sie die Version an den Selektor
  an, etwa `customer.App.data_tools:0.1.0`. Der Prozess löst den Selektor einmal beim Start auf.
- `tools: ["*"]` stellt alle vom Endpoint angebotenen Tools für Copilot bereit. Die Einstellung
  umgeht keine Tool-Freigaben und vergibt keine Power-UI-Berechtigungen.

1. Wählen Sie in VS Code **Copilot** als Sitzungsziel. Öffnen Sie die Befehlspalette
   (**Strg+Umschalt+P** unter Windows/Linux, **Cmd+Umschalt+P** unter macOS), führen Sie
   **Chat: Open Customizations** aus und wählen Sie **MCP Servers**.
2. Klicken Sie bei `WorkbenchMCP` auf **Start** und prüfen Sie eine etwaige Vertrauensabfrage.
3. Wählen Sie in der Chat-Eingabe **Agent** (nicht **Ask**). Bitten Sie Copilot:
   **Suche mit `SearchModelComponents` von `WorkbenchMCP` nach `AI_AGENT`.**
   Prüfen und genehmigen Sie den Aufruf bei Bedarf. Klappen Sie ihn auf und prüfen Sie, ob das
   Tool ein Ergebnis geliefert hat. Eine Chat-Antwort allein bestätigt die Verbindung nicht.

Für das ältere Sitzungsziel **Local** gehört der Eintrag in `.vscode/mcp.json` unter `servers`
statt `mcpServers`; lassen Sie `tools` weg. Die
[VS-Code-MCP-Konfigurationsreferenz](https://code.visualstudio.com/docs/agents/reference/mcp-configuration)
beschreibt die Freigabe im Workspace und weitere Ablageorte.

### Dem Server vertrauen und Tool-Freigaben speichern

Die **Vertrauensfreigabe beim Start** erlaubt VS Code, den Server zu starten. Prüfen Sie
vor der Freigabe den PHP-Befehl, den Skriptpfad und den Endpoint-Selektor. Workspace-
Konfigurationen (`.mcp.json` oder `.vscode/mcp.json`) übernehmen die Einstellung
[Workspace Trust](https://code.visualstudio.com/docs/editing/workspaces/workspace-trust).
Bei Benutzerkonfigurationen kann VS Code beim ersten Start oder nach Änderungen erneut fragen.

Die **Tool-Freigabe** bestimmt, ob Copilot vor einem Tool-Aufruf nachfragt. Öffnen Sie in der
Abfrage das Menü neben **Allow in this Session** und wählen Sie **Always Allow**, falls
verfügbar. Prüfen Sie, ob die Freigabe für ein Tool oder den gesamten Server gilt. Geben Sie
vorzugsweise einzelne schreibgeschützte Tools frei: Eine Serverfreigabe kann auch Tools
umfassen, die Daten ändern.

Mit **Chat: Manage Tool Approval** in der Befehlspalette können Sie gespeicherte Freigaben
prüfen oder widerrufen. Wenn das Menü getrennte Optionen anbietet, überspringt
**without approval** die Abfrage vor dem Aufruf; **without reviewing result** ist eine
separate Entscheidung. Gespeicherte Freigaben gelten für den jeweiligen Agent Host.
Die verfügbaren Optionen hängen vom Sitzungsziel und den Organisationsrichtlinien ab.
Die Liste `tools` in der MCP-Konfiguration steuert die Verfügbarkeit, nicht die Freigabe.
Siehe [Freigaben und Berechtigungen in VS Code](https://code.visualstudio.com/docs/agents/run/approvals).

### MCP-Fehler in VS Code beheben

Ein gestarteter Server macht seine Tools nicht automatisch in jedem Chat verfügbar. Wenn
Copilot einen Server oder ein Tool als nicht verfügbar meldet, prüfen Sie im betroffenen Chat:

1. **Chat-Modus prüfen.** Wählen Sie **Copilot** als Sitzungsziel und wechseln Sie in der
   Chat-Eingabe von **Ask** zu **Agent**. Ein Verweis wie `#ToolName` im Prompt belegt nicht,
   dass Copilot das Tool im aktuellen Modus aufrufen kann.
2. **Server und Tool getrennt prüfen.** Öffnen Sie **Chat: Open Customizations → MCP Servers**
   und prüfen Sie, ob der Server aktiviert ist. Ist der Server in Copilots `mcp-config.json`
   konfiguriert, muss seine `tools`-Liste den exakten Tool-Namen oder `["*"]` enthalten.
   Prüfen Sie für Tools, die der VS-Code-Editor bereitstellt, den Bereich **Tools** im selben
   Editor. Fehlt der Server selbst, prüfen Sie die [Konfiguration oben](#visual-studio-code):
   den Ablageort, den obersten JSON-Schlüssel und die eindeutige Server-ID. Führen Sie bei
   Bedarf **Developer: Reload Window** aus.
3. **Erneut versuchen und den Aufruf prüfen.** Geben Sie `#` in die Chat-Eingabe ein, wählen
   Sie das Tool aus, falls es angeboten wird, und bitten Sie um eine schreibgeschützte Aktion.
   Klappen Sie die Tool-Schritte auf. Ist kein Aufruf sichtbar, versuchen Sie es in einem neuen
   **Agent**-Chat im selben Workspace. Ist ein Aufruf sichtbar, aber fehlgeschlagen, prüfen Sie
   dessen Fehlermeldung, statt allein aufgrund der Chat-Zusammenfassung die Konfiguration zu ändern.

Startet der Server nicht, wählen Sie im Servermenü **Show Output**, sofern verfügbar. Startet
er, aber das Tool fehlt, [prüfen Sie `tools/list` mit MCP Inspector](Testing_MCP_Servers.md#mit-mcp-inspector-testen).
Zeigt Inspector das Tool an, prüfen Sie die VS-Code-Einstellungen für den betroffenen Chat.
Andernfalls prüfen Sie die Tools und Skills des Power-UI-Endpoints.

## PhpStorm

1. Öffnen Sie in PhpStorm mit AI Assistant **Settings → Tools → AI Assistant → Model Context Protocol (MCP)**.
2. Fügen Sie einen Server vom Typ **STDIO** hinzu. Übernehmen Sie das obige `mcpServers`-JSON,
   behalten Sie im Server-Eintrag aber nur `command` und `args`. Setzen Sie **Working directory**
   separat auf das Stammverzeichnis der ExFace-Installation. Wählen Sie, ob der Server global
   oder nur im Projekt verfügbar sein soll.
3. Bestätigen Sie mit **OK** und **Apply**. Prüfen Sie in der Spalte **Status** die Verbindung
   und die verfügbaren Tools. Bitten Sie im AI-Assistant-Chat um eine schreibgeschützte Suche
   oder wählen Sie das Tool über das `/`-Menü aus.

Verbindungs- und Protokolloptionen beschreibt
[JetBrains AI Assistant: MCP](https://www.jetbrains.com/help/ai-assistant/mcp.html).

## Fehlerbehebung

| Problem | Was Sie prüfen können |
| --- | --- |
| Der Server startet nicht | Prüfen Sie **Show Output** in VS Code, falls verfügbar, oder die MCP-Protokolle in PhpStorm. Prüfen Sie PHP, Skriptpfad, Arbeitsverzeichnis, Betriebssystem-Authentifizierung und ob der Selektor eine aktive `McpServer`-Version findet. |
| Ein Tool fehlt | Prüfen Sie `tools/list` in Inspector. Fehlt das Tool auch dort, prüfen Sie Tools und Skills des Endpoints und starten Sie ihn neu. Ist das Tool dort vorhanden, prüfen Sie die Tool-Einstellungen des Clients. |
| Der Client meldet einen Protokoll-Parserfehler | Leiten Sie Anwendungs- und PHP-Diagnosen nach `STDERR`. Jede nicht leere Zeile auf `STDOUT` muss eine MCP-JSON-RPC-Nachricht sein. |

Starten Sie den MCP-Prozess nach Änderungen an Tools, Skills, Skill-Zuordnungen, Anweisungen
oder PHP-Code neu. Unter [MCP-Konversationsprotokoll](MCP_conversation_logging.md) erfahren
Sie, wie Sie Aufrufe und Ergebnisse in Power UI prüfen.

Befehle für Inspector und automatische Prüfungen finden Sie unter [MCP-Server testen](Testing_MCP_Servers.md).
