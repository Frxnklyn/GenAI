<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\ModelSearchTool;
use axenox\GenAI\Common\Mcp\AiToolMcpAdapter;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataTypes\StringDataType;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the MCP schema for model searches without executing model reads.
 */
class NumericSearchQueryTest extends TestCase
{
    /**
     * Numeric and string searches pass the MCP validator, but booleans do not.
     */
    public function testAcceptsNumericAndStringQueries() : void
    {
        $tool = $this->createTool([]);
        $schema = (new AiToolMcpAdapter($tool))->createDefinition()->inputSchema;
        $validator = new SchemaValidator();

        foreach (['AI_AGENT', '00123', 123, 0, 12.5] as $query) {
            $arguments = ['search_query' => $query];
            self::assertSame([], $validator->validateAgainstJsonSchema($arguments, $schema));
            self::assertSame($query, $tool->normalizeArguments($arguments)[0]);
        }
        self::assertNotEmpty($validator->validateAgainstJsonSchema(['search_query' => true], $schema));
    }

    /**
     * A configured argument type still restricts the published schema.
     */
    public function testConfiguredDataTypeOverridesDefaultUnion() : void
    {
        $tool = $this->createTool(['data_type' => ['alias' => StringDataType::class]]);
        $schema = (new AiToolMcpAdapter($tool))->createDefinition()->inputSchema;
        $validator = new SchemaValidator();

        self::assertSame([], $validator->validateAgainstJsonSchema(['search_query' => '123'], $schema));
        self::assertNotEmpty($validator->validateAgainstJsonSchema(['search_query' => 123], $schema));
    }

    /**
     * Creates the tool without a component enum that requires the installed registry.
     *
     * @param array<string, mixed> $queryOverrides
     */
    private function createTool(array $queryOverrides) : ModelSearchTool
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'numeric-search-query-test',
            'DEBUG.LIVE_CLASS_AUTOLOADER' => false
        ]);
        return new ModelSearchTool($workbench, new UxonObject([
            'name' => 'SearchModelComponents',
            'arguments' => [
                $queryOverrides,
                ['data_type' => ['alias' => StringDataType::class]]
            ]
        ]));
    }
}
