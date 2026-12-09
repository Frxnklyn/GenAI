# AI skills

[Deutsch](../../Translations/de/AI/Skills/index.md)

AI skills are reusable, non-versioned building blocks for agents. A skill can contain instructions, concepts, and tools. All three parts are optional.

Skills are managed in Power UI under **Administration > AI > AI Skills**. A skill can be global or owned by an app. Each record also has a PHP prototype, optional Markdown instructions, and optional UXON configuration. `GenericSkill` is the standard prototype.

## Using a skill

Assign skills in the skill list of an agent version. Their instructions are appended to the system prompt after the agent instructions, and their tools are made available automatically.

If an assigned skill no longer exists, it is skipped when loading an agent or MCP server. A warning exception in the server log identifies the missing skill and the affected agent version. Other assigned skills continue to load.

For composing nested skill instructions, see [Nested skills in the Concepts documentation](../Concepts/index.md#nested-skills).

## Skill configuration

A skill is configured similarly to a normal agent: its instructions contain the prompt text, while `CONFIG_UXON` contains its structured configuration. See the UXON prototypes for [`GenericAssistant`](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CAgents%5CGenericAssistant) and [`GenericSkill`](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CSkills%5CGenericSkill).

The standard `GenericSkill` accepts these optional properties in `CONFIG_UXON`:

- `concepts`: placeholders used inside the skill instructions - see [Concepts documentation](../Concepts/index.md).
- `skills`: named nested skills.
- `tools`: named tool configurations contributed to the agent.

Concepts are generated parts of the skill instructions. Configuration and examples for concepts and nested skill instructions are described in the [Concepts documentation](../Concepts/index.md).

Tool names should be unique where possible. If the same name occurs more than once, the later nested skill takes precedence. A tool configured directly in the current skill takes precedence over its included skills, and a tool configured directly on the agent takes precedence over all skill tools. A warning is stored in the conversation when a tool is replaced this way.

## MCP endpoints

Skills assigned to an `McpServer` endpoint act as reusable tool bundles. Direct and nested skill
tools are advertised through MCP without creating an AI prompt. Skill instructions and concepts,
including tools contributed by concepts, are prompt-dependent and are therefore not loaded by MCP.
Tools configured directly on the endpoint take precedence over tools with the same name from a
skill.

Restart the MCP process after changing a skill or its assignment. Skills are non-versioned, so a
skill change affects every endpoint version that uses it after restart.

## Custom prototypes

Apps can provide custom skill prototypes under `AI/Skills/*.php`. A prototype must implement `AiSkillInterface`; extending the behavior of `GenericSkill` is the normal starting point. The selected prototype controls the UXON properties offered by the Power UI editor.