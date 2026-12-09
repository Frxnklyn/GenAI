# KI-Skills

[English](../../../../AI/Skills/index.md)

KI-Skills sind wiederverwendbare, nicht versionierte Bausteine für Agenten. Ein Skill kann Instructions, Concepts und Tools enthalten. Alle drei Bestandteile sind optional.

Skills werden in Power UI unter **Administration > AI > AI Skills** verwaltet. Ein Skill kann global oder einer App zugeordnet sein. Jeder Datensatz besitzt außerdem einen PHP-Prototyp sowie optionale Markdown-Instructions und eine optionale UXON-Konfiguration. `GenericSkill` ist der Standardprototyp.

## Skill verwenden

Skills werden in der Skill-Liste einer Agent-Version zugeordnet. Ihre Instructions werden nach den Agent-Instructions an den System-Prompt angehängt und ihre Tools automatisch bereitgestellt.

Existiert ein zugeordneter Skill nicht mehr, wird er beim Laden eines Agenten oder MCP-Servers übersprungen. Eine als Warnung protokollierte Exception im Serverprotokoll nennt den fehlenden Skill und die betroffene Agent-Version. Andere zugeordnete Skills werden weiterhin geladen.

Die Einbindung verschachtelter Skill-Instructions beschreibt der Abschnitt [Verschachtelte Skills in der Concepts-Dokumentation](../Concepts/index.md#verschachtelte-skills).

## Skill-Konfiguration

Ein Skill wird ähnlich wie ein normaler Agent konfiguriert: Die Instructions enthalten den Prompt-Text, während `CONFIG_UXON` die strukturierte Konfiguration enthält. Siehe die UXON-Prototypen für [`GenericAssistant`](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CAgents%5CGenericAssistant) und [`GenericSkill`](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CSkills%5CGenericSkill).

Der Standardprototyp `GenericSkill` akzeptiert folgende optionale Eigenschaften in `CONFIG_UXON`:

- `concepts`: Platzhalter innerhalb der Skill-Instructions - siehe [Concepts-Dokumentation](../Concepts/index.md).
- `skills`: benannte verschachtelte Skills.
- `tools`: benannte Tool-Konfigurationen, die dem Agenten bereitgestellt werden.

Concepts sind generierte Teile der Skill-Instructions. Konfiguration und Beispiele für Concepts und verschachtelte Skill-Instructions sind in der [Concepts-Dokumentation](../Concepts/index.md) beschrieben.

Tool-Namen sollten möglichst eindeutig sein. Kommt derselbe Name mehrfach vor, hat der später eingebundene Skill Vorrang. Ein direkt im aktuellen Skill konfiguriertes Tool hat Vorrang vor seinen eingebundenen Skills. Ein direkt am Agenten konfiguriertes Tool hat Vorrang vor allen Skill-Tools. Wenn dabei ein Tool ersetzt wird, wird eine Warnung in der Conversation gespeichert.

## MCP-Endpunkte

Skills, die einem `McpServer`-Endpunkt zugeordnet sind, dienen als wiederverwendbare Tool-Bündel.
Direkte und verschachtelte Skill-Tools werden über MCP veröffentlicht, ohne einen KI-Prompt zu
erzeugen. Skill-Instructions und Concepts, einschließlich der von Concepts beigesteuerten Tools,
sind promptabhängig und werden deshalb von MCP nicht geladen. Direkt am Endpunkt konfigurierte
Tools haben Vorrang vor gleichnamigen Skill-Tools.

Nach einer Änderung eines Skills oder seiner Zuordnung muss der MCP-Prozess neu gestartet werden.
Skills sind nicht versioniert. Eine Skill-Änderung wirkt sich daher nach dem Neustart auf alle
Endpunktversionen aus, die diesen Skill verwenden.

## Eigene Prototypen

Apps können eigene Skill-Prototypen unter `AI/Skills/*.php` bereitstellen. Ein Prototyp muss `AiSkillInterface` implementieren; die Erweiterung des Verhaltens von `GenericSkill` ist der übliche Ausgangspunkt. Der ausgewählte Prototyp bestimmt die UXON-Eigenschaften im Power-UI-Editor.