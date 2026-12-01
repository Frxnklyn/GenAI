# MCP-Server testen

[English](../../../MCP/Testing_MCP_Servers.md)

Mit MCP Inspector prüfen Sie unabhängig von der IDE, welche Tools ein Endpoint anbietet.
Pfade und Endpoint-Konfiguration beschreibt [CLI-MCP-Server verwenden](Using_CLI_MCP_servers.md).

## Mit MCP Inspector testen

Vergleichen Sie vor der Installation die Ausgabe von `node -v` mit den
[aktuellen Inspector-Anforderungen](https://github.com/modelcontextprotocol/inspector/blob/main/docs/v1-to-v2-migration.md#requirements).
Führen Sie diese PowerShell-Befehle im **Stammverzeichnis der ExFace-Installation** aus und
passen Sie Skriptpfad, Selektor und Tool bei Bedarf an:

```powershell
npm install --global @modelcontextprotocol/inspector
mcp-inspector --cli php .\vendor\bin\mcp axenox.GenAI.ide_mcp_server --method tools/list --format json
mcp-inspector --cli php .\vendor\bin\mcp axenox.GenAI.ide_mcp_server --method tools/call --tool-name SearchModelComponents --tool-arg search_query=AI_AGENT
```

Die interaktive Oberfläche öffnen Sie mit
`mcp-inspector php .\vendor\bin\mcp axenox.GenAI.ide_mcp_server`.
Um die Trennung zweier Endpoints zu prüfen, rufen Sie `tools/list` für beide Selektoren auf
und vergleichen jedes Ergebnis mit der jeweiligen Endpoint-Konfiguration.

## Automatische Prüfung

Führen Sie im **GenAI-Paketverzeichnis** `composer test:unit` für die Workbench-unabhängigen
Tests aus. [Tests](../Testing/index.md) beschreibt die Ausführung innerhalb von ExFace.
Wenden Sie für den Beispiel-Endpoint zuerst die Konversationsschema- und Modellmigrationen an.
Führen Sie dann aus:

```powershell
.\Tests\Integration\Mcp\assert-endpoint-smoke.ps1 -EndpointSelector axenox.GenAI.ide_mcp_server
```

Der Smoke-Test prüft das angebotene Schema, Argumentnormalisierung, schreibgeschützte Aufrufe
mit Text und Zahlen, die Ablehnung ungültiger Argumente, die Verarbeitung nach Fehlern und
sauberes `STDOUT`. Das Beispiel-Tool hat keine Enum-Werte oder Standardargumente; dafür ist
ein Tool mit entsprechenden Metadaten erforderlich. Sie können die JSON-RPC-Testdaten auch
direkt übergeben:

```powershell
Get-Content .\Tests\Integration\Mcp\endpoint-smoke.jsonl | php .\bin\mcp axenox.GenAI.ide_mcp_server
```

Ohne Client wartet der gestartete Prozess auf Anfragen über `STDIN`. Das Schließen von
`STDIN` beendet den Prozess.

## Konversationsprotokoll prüfen

`McpConversationContractTest` prüft Gruppierungsgrenzen, die Trennung expliziter Chats,
Anfrage-/Fiber-Isolation, gesperrte Ausführung bei fehlender initialer Speicherung, Ablehnungen
durch das SDK vor der Ausführung und Konvertierung dauerhafter Diagnosen. Diese Workbench-
unabhängigen Tests beweisen weder konkurrierende Datenbankvergabe noch Autorisierung. Ohne
die erforderlichen Migrationen bleiben Tool-Aufrufe beim Live-Smoke-Test absichtlich gesperrt,
statt ohne Protokoll ausgeführt zu werden.

Prüfen Sie in der konfigurierten Installation auch initiale und abgeschlossene Nachrichten,
abgewiesene Versuche, gemeinsame Gruppierung und überlappende Anfragen. Der Smoke-Test sendet
absichtlich ungültige Anfragen; Warnungen im [Konversationsprotokoll](MCP_conversation_logging.md)
sind deshalb zu erwarten.
