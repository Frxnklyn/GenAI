# Agent concept reference

[Deutsch](../../Translations/de/AI/Concepts/index.md)

Concepts provide context that an agent should receive automatically with its instructions. They resolve named placeholders while the prompt is being built, before the request is sent to the LLM. This makes them suitable for information that is required in every relevant conversation and should not depend on the model deciding to call a tool.

Use concepts for stable background knowledge, mandatory rules, a small current schema, or context derived from the input row. Do not use them to preload large or rarely needed information: concept output increases prompt construction time and is included in the model context even when the current question does not need it. In those cases, expose a tool and let the model retrieve details on demand.

This page documents all concept prototypes currently provided by `axenox.GenAI` and explains when and how to use them.

## Configuring a concept

A concept is configured below `concepts` in `CONFIG_UXON`. The object key is the placeholder name and should describe the content, for example `platform_docs` or `database_schema`. Insert that key into `INSTRUCTIONS` as `[#placeholder_name#]` at the exact position where the rendered content should appear.

A good placeholder name indicates why the section exists. Ambiguous names may expose context without making it useful. The same configuration applies to concepts inside a skill's instructions.

```json
{
  "concepts": {
    "platform_docs": {
      "alias": "axenox.GenAI.AppDocsConcept",
      "app_alias": "exface.Core",
      "starting_page": "index.md",
      "depth": 0
    }
  }
}
```

```md
## Platform documentation

[#platform_docs#]
```

Concept output is generated when the prompt is rendered and cached for that concept instance. Place the placeholder below a descriptive heading so the model understands why the generated content is present. Some concepts can also suggest tools that the agent should expose; `AppDocsConcept`, for example, adds a documentation retrieval tool for linked details.

## Nested skills

Skills assigned directly to an agent version are appended automatically after the agent instructions; they do not need placeholders. Skills nested inside another skill can instead be placed at a specific position in the parent skill's instructions.

Configure a nested skill below `skills` in the parent skill's `CONFIG_UXON`:

```json
{
  "skills": {
    "lookup": {
      "alias": "my.App.lookup"
    }
  }
}
```

The tools of `my.App.lookup` are imported automatically into the parent skill. To also include its instructions, insert the local name `lookup` like a concept:

```markdown
Use the following lookup instructions:

[#lookup#]
```

The included skill prepares its own concepts and nested skills before its instructions are inserted. If the placeholder is omitted, its tools are still imported, but its instructions are not inserted. See the [skill reference](../Skills/index.md) for assignment and tool-name collision rules.

## Contextual and row placeholders

Concept configuration can depend on the prompt context. For example, `[#~input:UID#]` reads `UID` from the first prompt input row and can supply a data-sheet filter. The caller resolves this contextual value before constructing the concept.

Nested templates are rendered later by the concept itself. For example, `DataPrintoutConcept` resolves `[#~data:NAME#]` separately for each returned data row. This row placeholder must remain unchanged during the initial configuration pass.

`GenericAssistant` and `GenericSkill` use a copy of their configuration renderer with `setIgnoreUnknownPlaceholders(true)`. Contextual placeholders are resolved, while unknown placeholders remain unchanged for the concept's own rendering pass. This uses the same Core mechanism as `DataSheetPlaceholder` and `DataColumnArrayPlaceholders`; concepts do not need a separate placeholder declaration API.

Only the intermediate configuration pass is permissive. Final prompt and row rendering remain strict, and errors raised by a registered contextual resolver still propagate. Other callers must resolve contextual filter placeholders themselves before constructing the concept. `DataPrintoutConcept` rejects unresolved caller placeholders in its `data_sheet` configuration.

## `AppDocsConcept`

**Alias:** `axenox.GenAI.AppDocsConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CAppDocsConcept)

**Purpose.** Renders one entry page from an installed app's Markdown documentation into the agent instructions and can optionally include linked pages.

**Use when.** Every conversation needs a compact introduction to an app, its terminology, or its documentation structure. A shallow page containing links is especially useful because it gives the model orientation while `GetDocsTool` can retrieve details later.

**Do not use when.** Do not render a complete documentation tree into every prompt. Large depth values increase I/O, latency, and context size even for unrelated questions.

| UXON property | Default | Description |
| --- | --- | --- |
| `app_alias` | Required | App whose documentation is loaded. |
| `starting_page` | `index.md` | First documentation page to render. |
| `depth` | `0` | Number of linked documentation levels to include; `0` renders only the starting page. |
| `hide_title` | `false` | Removes the first top-level page title. |
| `heading_level` | Unchanged | Normalizes the first heading to the selected level and shifts nested headings accordingly. |

**How to use.** Set `app_alias` and choose a focused `starting_page`. Start with `depth: 0`; increase it only when linked pages are small and required for nearly every request. Use `hide_title` and `heading_level` to fit the rendered page below the surrounding instruction heading.

**Result and limits.** The documentation Markdown printer produces the inserted content. The concept also suggests `GetDocsTool`, allowing the model to follow relevant links on demand. Resolution fails when the app or starting page has no documentation.

## `AppFolderConcept`

**Alias:** `axenox.GenAI.AppFolderConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CAppFolderConcept)

**Purpose.** Lists the prototype folders registered in the current Workbench so the agent knows where to find or place PHP prototype classes.

**Use when.** The agent works with app code and needs a short guide to the folder and class naming conventions.

**Do not use when.** The agent needs to find a specific class or verify that a folder exists in a particular app. This concept does not scan app files.

**How to use.** Assign the alias to a concept placeholder in the agent instructions. No additional settings are required.

**Result and limits.** The Markdown list is sorted by folder path relative to the app root. It includes only component types with a registered prototype folder and mentions a class suffix only when one is defined. The concept does not add tools.

## `AppsInstalledConcept`

**Alias:** `axenox.GenAI.AppsInstalledConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CAppsInstalledConcept)

**Purpose.** Gives the agent an inventory of apps registered on the current Workbench.

**Use when.** The agent needs to identify the relevant app or find its documentation.

**Do not use when.** The agent needs the contents of a specific documentation page. Use `AppDocsConcept` to include that page directly.

**How to use.** Assign the alias to a concept placeholder in the agent instructions. No additional settings are required.

**Result and limits.** The Markdown list is sorted by alias and includes each app's name, alias, vendor-relative path, and description if set. It links to `Docs/index.md` and `.github/copilot-instructions.md` only when the files exist. It also links to the configured introduction (`DOCS_INTRO`) if set. It does not read the linked files or add tools.

## `DataPrintoutConcept`

**Alias:** `axenox.GenAI.DataPrintoutConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CDataPrintoutConcept)

**Purpose.** Reads a configured data sheet and inserts a text or Markdown template for every returned row.

**Use when.** A small, filtered set of current business data must be present in the instructions before the model answers.

**Do not use when.** Data is large or only occasionally needed. Expose a data-reading tool instead.

| UXON property | Description |
| --- | --- |
| `data_sheet` | Required data sheet definition, including object, columns, filters and optional sorting/pagination. |
| `template` | Required row template; `[#~data:ATTRIBUTE_ALIAS#]` inserts a formatted column value. |

```json
{
  "instructions": "Current webservice:\n\n[#current_webservice#]",
  "concepts": {
    "current_webservice": {
      "alias": "axenox.GenAI.DataPrintoutConcept",
      "data_sheet": {
        "object_alias": "axenox.ETL.webservice",
        "columns": [
          {"attribute_alias": "NAME"},
          {"attribute_alias": "DESCRIPTION"}
        ],
        "filters": {
          "operator": "AND",
          "conditions": [
            {"expression": "UID", "comparator": "==", "value": "[#~input:UID#]"}
          ]
        },
        "rows_limit": 1
      },
      "template": "## [#~data:NAME#]\n\n[#~data:DESCRIPTION#]"
    }
  }
}
```

**How to use.** Include every template column in `data_sheet.columns` and constrain the result using filters and, where appropriate, `rows_limit`. The caller resolves contextual placeholders such as `[#~input:UID#]` before constructing the concept. `GenericAssistant` and `GenericSkill` preserve the concept's `~data:` placeholders during this initial pass.

**Result and limits.** Rows retain the sheet's order and are separated by a blank line. No matching rows produce empty output. Values are formatted by their data type without Markdown escaping. The concept does not add tools. Missing required configuration, unresolved caller placeholders anywhere in `data_sheet`, unresolved row-template placeholders and data-read errors raise exceptions.

## `MarkdownFilesConcept`

**Alias:** `axenox.GenAI.MarkdownFilesConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CMarkdownFilesConcept)

**Purpose.** Loads one or more Markdown files and inserts their combined content into the instructions in a defined order.

**Use when.** Agent rules or domain knowledge are maintained as reusable Markdown files, such as repository instructions, coding conventions, or a short business glossary. This keeps shared material outside individual agent records.

**Do not use when.** Do not include volatile data or large reference manuals that are only occasionally needed. Use a suitable retrieval tool for those details.

| UXON property | Default | Description |
| --- | --- | --- |
| `file_paths` | Required | Ordered list of relative or absolute Markdown file paths. |
| `base_path` | Vendor directory | Base directory used for relative paths. |
| `heading_level` | Unchanged | Normalizes headings to begin at the selected level. |
| `strip_front_matter` | `false` | Removes YAML or TOML front matter before rendering. |

**How to use.** List the required files in `file_paths` in the order they should appear. Relative paths are resolved below `base_path`, which defaults to the vendor directory. Use `strip_front_matter` when metadata should not reach the model and `heading_level` to integrate file headings into the surrounding instructions.

**Result and limits.** The result is the concatenated Markdown content. Missing configuration or unreadable files prevent useful resolution. Keep the list small because every included file contributes to each prompt.

## `MetamodelDbmlConcept`

**Alias:** `axenox.GenAI.MetamodelDbmlConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CMetamodelDbmlConcept)

**Purpose.** Generates a compact DBML schema from selected ExFace metaobjects, including attributes, enum values, and relationships where available.

**Use when.** A data-oriented agent must understand the same bounded object model in nearly every request, for example when producing queries or explaining relations for one app.

**Do not use when.** Do not inject the complete metamodel. If objects vary by question, let the agent discover them with `ModelObjectInfoTool` instead.

| UXON property | Description |
| --- | --- |
| `object_filters` | ExFace condition group used to select the objects included in the schema. |

```json
{
  "alias": "axenox.GenAI.MetamodelDbmlConcept",
  "object_filters": {
    "operator": "AND",
    "conditions": [
      { "expression": "APP__ALIAS", "comparator": "==", "value": "my.App" }
    ]
  }
}
```

**How to use.** Configure a non-empty `object_filters` condition group that selects only the relevant app, namespace, connection, or object set. Filters may contain prompt input placeholders such as `[#~input:UID#]` when the schema depends on the first input row.

**Result and limits.** The result is DBML suitable for model context, not executable database DDL. Relationships are included only between objects present in the selected schema. Rendering broad selections increases database work and prompt size. Objects backed by custom SQL statements may not be representable as normal DBML tables.

## `SqlDbmlConcept`

**Alias:** `axenox.GenAI.SqlDbmlConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CSqlDbmlConcept)

**Purpose.** Generates DBML only for table-like metaobjects backed by SQL data connectors and identifies the database engine in the output.

**Use when.** An SQL assistant needs the physical table-oriented schema for one selected connection or app in every conversation. It is more precise than `MetamodelDbmlConcept` when the task is specifically about SQL.

**Do not use when.** Do not use it for non-SQL connectors, custom SQL objects, or general conceptual object documentation.

**How to use.** Supply the same narrowly scoped `object_filters` condition group as for `MetamodelDbmlConcept`. Filtering by a connection from `[#~input:FIELD#]` is useful when an AI chat is opened for a selected data connection.

**Result and limits.** The concept uses the same physical-schema renderer as `SqlDbmlTool` and emits DBML for engines such as MySQL, MariaDB, PostgreSQL, Oracle, Microsoft SQL Server, and ODBC SQL. Relationships are included only between selected tables. Resolution fails when no suitable SQL objects match the configuration.

## `ToolCallConcept`

**Alias:** `axenox.GenAI.ToolCallConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CToolCallConcept)

**Purpose.** Invokes a tool during prompt construction and inserts the tool result directly into the instructions.

**Use when.** Dynamic information must already be present before the model can decide what to do, for example the selected log entry, a schema determined by the input row, or a small current directory overview.

**Do not use when.** Do not use it for expensive, broad, or optional calls. A normal agent tool is preferable when the information is only needed for some questions. Never use silent empty output as the only enforcement mechanism for a critical rule.

| UXON property | Description |
| --- | --- |
| `tool_name` | Name of a tool already configured on the agent. |
| `tool_definition` | Inline UXON definition for a temporary tool. Its function name defaults to the concept placeholder. |
| `arguments` | Ordered values passed to the selected tool. |

Arguments use the tool's shared binding and validation before invocation: omitted values receive
configured defaults or optional `null` values, while missing required values and excess arguments
are rejected. Explicit `null` is not replaced by a default.

**How to use.** Set `tool_name` to call a tool already exposed by the agent, or provide an inline `tool_definition` for a tool that the model itself should not call. Pass positional values through `arguments`. Input placeholders such as `[#~input:FIELD#]` can derive configuration or arguments from the first prompt input row. Omitting both tool selectors is a configuration error.

**Result and limits.** Tool front matter is converted to Markdown before insertion. Exceptions are added to prompt warnings when supported. Other failures are logged and produce empty concept output. Because the call runs before every model response, keep it inexpensive, narrowly filtered, and bounded.

## `ToolIntroductionConcept`

**Alias:** `axenox.GenAI.ToolIntroductionConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CToolIntroductionConcept)

**Purpose.** Generates a Markdown overview of the tools currently exposed by the agent, including descriptions, rules, and prototype information.

**Use when.** An agent has several tools whose built-in rules or prototype descriptions should be visible in the system instructions without manually duplicating them. This is useful while tool collections evolve between agent versions.

**Do not use when.** Do not treat an automatically generated catalog as a replacement for workflow instructions. The agent still needs concise rules describing which tool to use first and when a call is mandatory.

| UXON property | Default | Description |
| --- | --- | --- |
| `heading_level` | `2` | Heading level used for each tool section. |
| `show_description` | `true` | Includes the tool's LLM-facing description. |
| `show_rules` | `true` | Includes mandatory rules returned by the tool. |
| `show_prototype_description` | `true` | Includes prototype documentation, or uses it as a fallback when no description exists. |

**How to use.** Insert the concept placeholder where the tool overview should appear. Select the desired detail with `show_description`, `show_rules`, and `show_prototype_description`, and set `heading_level` to fit the surrounding document structure.

**Result and limits.** The result contains one Markdown section per tool; tools without selected content are skipped. Enabling every detail for many tools can create a large system prompt, so include only information the model needs to choose and operate the tools correctly.

## `MockConcept`

**Alias:** `axenox.GenAI.MockConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CMockConcept)

**Purpose.** Replaces a concept placeholder with a fixed value.

**Use when.** Tests must isolate prompt behavior from changing files, data, schemas, or tool output. It is also useful for testing how an agent responds to a known context fragment.

**Do not use when.** Do not use fixed mock content as production context or present it as current system state.

| UXON property | Description |
| --- | --- |
| `value` | Required output that replaces the placeholder. |

**How to use.** Configure the exact `value` that should replace the placeholder and keep the same placeholder name used by the real concept under test.

**Result and limits.** The configured string is returned unchanged, making tests deterministic. It does not validate or simulate the behavior of the real data source.

## `UiWidgetInfoConcept`

**Alias:** `axenox.GenAI.UiWidgetInfoConcept` | [UXON prototype](api/docs/exface/Core/Docs/UXON/UXON_prototypes.md?selector=%5Caxenox%5CGenAI%5CAI%5CConcepts%5CUiWidgetInfoConcept)

**Status.** This prototype is present in the package but is not implemented yet. Its output method returns no widget documentation and it exposes no configurable UXON properties.

**Current recommendation.** Do not use it in an active agent configuration. Use `UiWidgetInfoTool` when the model should inspect a page or widget on demand. If widget context must be injected automatically, call that tool through `ToolCallConcept` with a bounded URL and optional widget ID.

## Choosing a concept

| Requirement | Concept |
| --- | --- |
| Include a small section of app documentation | `AppDocsConcept` |
| Find where to look for or place prototype classes | `AppFolderConcept` |
| List installed apps and find their documentation | `AppsInstalledConcept` |
| Print selected data rows using a text template | `DataPrintoutConcept` |
| Include maintained Markdown instruction files | `MarkdownFilesConcept` |
| Describe selected metaobjects as a schema | `MetamodelDbmlConcept` |
| Describe SQL-backed table objects only | `SqlDbmlConcept` |
| Insert current tool output during prompt construction | `ToolCallConcept` |
| Introduce all tools exposed by the agent | `ToolIntroductionConcept` |
| Supply deterministic test context | `MockConcept` |

Choose a concept only when its output is required before the model can answer. Prefer tools for details that are large, volatile, sensitive, expensive to retrieve, or only occasionally needed. A common pattern is to use a concept for a small linked overview and a tool for the linked details.
