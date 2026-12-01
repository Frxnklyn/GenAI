# MCP-Server

[English](../../../MCP/index.md)

GenAI stellt ExFace-Tools über das Model Context Protocol (MCP) für Clients wie VS Code bereit.
In Power UI richten Sie einen aktiven, versionierten `McpServer`-Endpoint ein und wählen die
verfügbaren Tools aus. Der Client startet den Endpoint als PHP-Prozess und kommuniziert über
Standardeingabe und -ausgabe (stdio). Für MCP ist kein eigener Webserver nötig.

<!-- BEGIN SubPageList:depth=1 -->
- [CLI-MCP-Server verwenden](Using_CLI_MCP_servers.md) — einen Endpoint in Power UI einrichten,
  in VS Code oder PhpStorm hinzufügen und Freigaben festlegen.
- [MCP-Server testen](Testing_MCP_Servers.md) — Endpoints untersuchen und automatische Prüfungen ausführen.
- [MCP-Inspector-Fassade](MCP_Inspector_facade.md) — Inspector über Power UI starten und öffnen.
- [MCP-Konversationsprotokoll](MCP_conversation_logging.md) — Gruppierung konfigurieren und die
  Einträge der Konversationsübersicht einordnen.
<!-- END SubPageList -->
