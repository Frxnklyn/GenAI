<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Tools;

use axenox\GenAI\AI\Tools\DataSheetReadTool;
use axenox\GenAI\Common\ApiAdapters\CompletionsApiRequestAdapter;
use axenox\GenAI\Common\DataQueries\AiQuery;
use axenox\GenAI\DataConnectors\OpenAiConnector;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Verifies nullable query schemas and input normalization without reading persisted data.
 */
class DataSheetReadToolTest extends TestCase
{
    /**
     * Alias requirements must reach the LLM in the tool definition, not just class documentation.
     *
     * @return void
     */
    public function testExposesAliasRulesInModelRequest() : void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $tool = new DataSheetReadTool($workbench, new UxonObject([
            'name' => 'read_data',
            'description' => 'Read business data.'
        ]));
        $connector = new OpenAiConnector(
            new DataConnectorSelector($workbench, OpenAiConnector::class),
            new UxonObject(['model' => 'fixture'])
        );
        $adapter = new CompletionsApiRequestAdapter($connector);
        $query = (new AiQuery($workbench))->addTool($tool);
        $request = json_decode($adapter->buildBody($query), false, 512, JSON_THROW_ON_ERROR);
        $description = $request->tools[0]->function->description;

        self::assertStringContainsString('MUST be valid attribute aliases', $description);
        self::assertStringContainsString('nested filter groups', $description);
        self::assertStringContainsString('never guess aliases', $description);
    }

    /**
     * Null optional properties are removed from every supported UXON input representation.
     *
     * @param string $format
     * @return void
     */
    #[DataProvider('inputFormats')]
    public function testTreatsNullQueryOptionsAsOmitted(string $format) : void
    {
        $required = [
            'object_alias' => 'exface.Core.PAGE',
            'columns' => [['expression' => 'NAME']],
            'rows_offset' => 0
        ];
        $input = $required + [
            'filters' => null,
            'sorters' => null,
            'aggregators' => null,
            'rows_limit' => null
        ];
        switch ($format) {
            case 'json':
                $input = json_encode($input, JSON_THROW_ON_ERROR);
                break;
            case 'uxon':
                $input = new UxonObject($input);
                break;
        }

        $method = new ReflectionMethod(DataSheetReadTool::class, 'normalizeDataSheetInput');
        $normalized = $method->invoke(null, $input);

        self::assertSame($required, $normalized->toArray());
        if ($input instanceof UxonObject) {
            self::assertTrue($input->hasProperty('filters'), 'Do not mutate the caller\'s UXON.');
        }
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function inputFormats() : iterable
    {
        yield 'structured JSON' => ['array'];
        yield 'JSON string' => ['json'];
        yield 'UXON object' => ['uxon'];
    }

    /**
     * Empty options, zero offsets and actual conditions must not be discarded.
     *
     * @return void
     */
    public function testPreservesExplicitQueryOptions() : void
    {
        $input = [
            'object_alias' => 'exface.Core.PAGE',
            'columns' => [['expression' => 'NAME']],
            'filters' => [
                'operator' => 'AND',
                'conditions' => [['expression' => 'NAME', 'comparator' => '==', 'value' => 'Example']],
                'nested_groups' => []
            ],
            'sorters' => [],
            'aggregators' => [],
            'rows_limit' => 25,
            'rows_offset' => 0
        ];
        $method = new ReflectionMethod(DataSheetReadTool::class, 'normalizeDataSheetInput');

        self::assertSame($input, $method->invoke(null, $input)->toArray());
    }

    /**
     * Strict schemas accept null options without relaxing required fields or concrete constraints.
     *
     * @return void
     */
    public function testSchemaAcceptsNullOptionsAndRejectsInvalidValues() : void
    {
        // Core schema helpers use constants initialized by Workbench.
        new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $schema = json_decode(json_encode(
            DataSheetReadTool::getArgumentsJsonSchema()['data_sheet'],
            JSON_THROW_ON_ERROR
        ));
        $input = [
            'object_alias' => 'exface.Core.PAGE',
            'columns' => [['expression' => 'NAME']],
            'filters' => null,
            'sorters' => null,
            'aggregators' => null,
            'rows_limit' => null,
            'rows_offset' => 0
        ];

        foreach ([
            [$input, true],
            [array_replace($input, ['rows_offset' => null]), false],
            [array_replace($input, ['filters' => []]), false],
            [array_replace($input, ['rows_offset' => -1]), false],
            [array_replace($input, ['rows_limit' => '25']), false],
            [array_replace($input, ['object_alias' => null]), false],
            [array_replace($input, ['columns' => null]), false],
            [array_diff_key($input, ['filters' => null]), false]
        ] as [$value, $valid]) {
            $value = json_decode(json_encode($value, JSON_THROW_ON_ERROR));
            $validator = new Validator();
            $validator->validate($value, $schema);

            self::assertSame($valid, $validator->isValid(), json_encode($value));
        }
    }
}
