# MCP-Server

[English](../../../MCP/index.md)

GenAI stellt ExFace-Tools über das Model Context Protocol (MCP) für Clients wie VS Code bereit.
In Power UI richten Sie einen aktiven, versionierten `McpServer`-Endpoint ein und wählen die
verfügbaren Tools aus. Der Client startet den Endpoint als PHP-Prozess und kommuniziert über
Standardeingabe und -ausgabe (stdio). Für MCP ist kein eigener Webserver nötig.

Fehlgeschlagene Tool-Ergebnisse enthalten für ihre Exceptions der Stufe Error `Log ID: xxx`-Verweise,
die den IDs im Power-UI-Fehlermonitor entsprechen. Über diese IDs finden Sie die vollständigen
serverseitigen Fehlerdetails. Validierungsablehnungen ohne protokollierte Exception enthalten
keinen Log-Verweis.
Diese IDs gehören zur Installation, in der der MCP-Prozess läuft. Eine Log-ID im Inhalt einer
HTTP-Antwort gehört dagegen zur entfernten API und muss in deren Serverprotokollen gesucht werden.

<!-- BEGIN SubPageList:depth=1 -->
- [CLI-MCP-Server verwenden](Using_CLI_MCP_servers.md) — einen Endpoint in Power UI einrichten,
  in VS Code oder PhpStorm hinzufügen und Freigaben festlegen.
- [MCP-Server testen](Testing_MCP_Servers.md) — Endpoints untersuchen und automatische Prüfungen ausführen.
- [MCP-Konversationsprotokoll](MCP_conversation_logging.md) — Gruppierung konfigurieren und die
  Einträge der Konversationsübersicht einordnen.
<!-- END SubPageList -->
