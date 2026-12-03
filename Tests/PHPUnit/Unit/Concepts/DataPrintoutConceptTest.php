<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Concepts;

use axenox\GenAI\AI\Agents\GenericAssistant;
use axenox\GenAI\AI\Concepts\DataPrintoutConcept;
use axenox\GenAI\AI\Skills\GenericSkill;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use axenox\GenAI\Exceptions\AiConceptConfigurationError;
use axenox\GenAI\Interfaces\AiPromptInterface;
use exface\Core\CommonLogic\EventManager;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Events\DataSheet\OnBeforeReadDataEvent;
use exface\Core\Events\DataSheet\OnReadDataEvent;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\Exceptions\TemplateRenderer\TemplateRendererRuntimeError;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\DataTypeFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use exface\Core\Templates\BracketHashStringTemplateRenderer;
use exface\Core\Templates\Placeholders\ArrayPlaceholders;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Exercises concept configuration and row rendering with a real, unstarted Workbench.
 * Read events supply local rows instead of accessing a database or persisted metamodel.
 */
class DataPrintoutConceptTest extends TestCase
{
    private Workbench $workbench;
    private MetaObjectInterface $object;
    private GenericAssistant $agent;

    /**
     * {@inheritDoc}
     * @see TestCase::setUp()
     */
    protected function setUp() : void
    {
        $this->workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue(
            $this->workbench,
            new Model($this->workbench)
        );
        /** Event dispatch remains real, but host application listeners are outside this fixture. */
        $events = new class($this->workbench) extends EventManager {
            /**
             * {@inheritDoc}
             * @see EventManager::registerStaticListeners()
             */
            protected function registerStaticListeners()
            {
            }
        };
        (new ReflectionProperty(Workbench::class, 'event_manager'))->setValue($this->workbench, $events);
        $connection = DataConnectionFactory::createFromPrototype($this->workbench, TransparentConnector::class);
        $this->object = MetaObjectFactory::createTemporary(
            $this->workbench, 'Printout fixture', '', DummyQueryBuilder::class, $connection
        );
        foreach (['UID', 'NAME', 'DESCRIPTION'] as $alias) {
            MetaObjectFactory::addAttributeTemporary(
                $this->object, $alias, $alias, $alias,
                DataTypeFactory::createFromPrototype($this->workbench, StringDataType::class)
            );
        }
        $this->agent = new GenericAssistant(new AiAgentSelector($this->workbench, GenericAssistant::class));
    }

    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
        parent::tearDown();
    }

    /**
     * Reads once and renders all rows, preserving literal placeholder text in data values.
     */
    public function testRendersEachRowWithBlankLineSeparators() : void
    {
        $reads = 0;
        $this->source([
            ['NAME' => 'First', 'DESCRIPTION' => 'Literal [#~data:NAME#]'],
            ['NAME' => 'Second', 'DESCRIPTION' => null]
        ], $reads);
        $concept = $this->concept($this->configuration());

        self::assertSame(
            ['printout' => "## First\nLiteral [#~data:NAME#]\n\n## Second\n"],
            $concept->resolve(['printout'])
        );
        self::assertSame(1, $reads);
    }

    /**
     * An empty result has no row template or separator.
     */
    public function testReturnsEmptyStringForNoRows() : void
    {
        $reads = 0;
        $this->source([], $reads);

        self::assertSame(['printout' => ''], $this->concept($this->configuration())->resolve(['printout']));
        self::assertSame(1, $reads);
    }

    /**
     * Missing configuration is reported before attempting a read.
     */
    public function testRejectsMissingDataSheet() : void
    {
        $this->expectException(AiConceptConfigurationError::class);
        $this->expectExceptionMessage('data_sheet');
        $this->concept(new UxonObject(['template' => 'Text']))->resolve(['printout']);
    }

    /**
     * A template must be configured even for an empty result.
     */
    public function testRejectsMissingTemplate() : void
    {
        $config = $this->configuration();
        $config->unsetProperty('template');
        $this->expectException(AiConceptConfigurationError::class);
        $this->expectExceptionMessage('template');
        $this->concept($config)->resolve(['printout']);
    }

    /**
     * Row rendering remains strict for placeholders without a matching resolver.
     */
    public function testRejectsUnknownRowPlaceholders() : void
    {
        $reads = 0;
        $this->source([['NAME' => 'First']], $reads);
        $config = $this->configuration();
        $config->setProperty('template', '[#~unknown:NAME#]');
        $this->expectException(TemplateRendererRuntimeError::class);
        $this->concept($config)->resolve(['printout']);
    }

    /**
     * Read failures must not be disguised as an empty result.
     */
    public function testPropagatesReadFailure() : void
    {
        $this->workbench->eventManager()->addListener(
            OnBeforeReadDataEvent::getEventName(),
            function () : void {
                throw new RuntimeException('Printout read failed.');
            }
        );
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Printout read failed.');
        $this->concept($this->configuration())->resolve(['printout']);
    }

    /**
     * The agent resolves input filters while deferring row placeholders to the concept.
     */
    public function testAgentPreservesRowTemplateDuringConfigurationRendering() : void
    {
        $reads = 0;
        $this->source([['NAME' => 'Selected', 'DESCRIPTION' => 'Details']], $reads);
        $config = $this->configuration();
        $config->setProperty('class', DataPrintoutConcept::class);
        $this->agent->importUxonObject(new UxonObject(['concepts' => ['printout' => $config]]));
        $prompt = $this->prompt();
        $renderer = new BracketHashStringTemplateRenderer($this->workbench);
        $renderer->addPlaceholder(new ArrayPlaceholders(['UID' => 'selected-id'], '~input:'));
        (new ReflectionMethod(GenericAssistant::class, 'initConcepts'))->invoke($this->agent, $prompt, $renderer);
        $concepts = (new ReflectionMethod(GenericAssistant::class, 'getConcepts'))->invoke($this->agent);
        $instructions = new BracketHashStringTemplateRenderer($this->workbench);
        $instructions->addPlaceholder($concepts[0]);

        self::assertSame("Data:\n## Selected\nDetails", $instructions->render("Data:\n[#printout#]"));
        self::assertSame(1, $reads);

        // Configuration rendering must not mutate the caller's renderer.
        $this->expectException(TemplateRendererRuntimeError::class);
        $renderer->render('[#~data:NAME#]');
    }

    /**
     * Skill concepts follow the same two-stage placeholder contract as agent concepts.
     */
    public function testSkillPreservesRowTemplateDuringConfigurationRendering() : void
    {
        $reads = 0;
        $this->source([['NAME' => 'Selected', 'DESCRIPTION' => 'Details']], $reads);
        $config = $this->configuration();
        $config->setProperty('class', DataPrintoutConcept::class);
        $skill = new GenericSkill($this->agent, $this->prompt(), 'skill', new UxonObject([
            'instructions' => "Data:\n[#printout#]",
            'concepts' => ['printout' => $config]
        ]));

        self::assertSame("Data:\n## Selected\nDetails", $skill->getInstructions());
        self::assertSame(1, $reads);
    }

    /**
     * Unknown placeholders survive configuration rendering but fail during final row rendering.
     */
    public function testAgentDefersUnknownPlaceholdersUntilRowRendering() : void
    {
        $reads = 0;
        $this->source([['NAME' => 'First']], $reads);
        $config = $this->configuration();
        $config->setProperty('class', DataPrintoutConcept::class);
        $config->setProperty('template', '[#~typo:NAME#]');
        $this->agent->importUxonObject(new UxonObject(['concepts' => ['printout' => $config]]));
        (new ReflectionMethod(GenericAssistant::class, 'initConcepts'))->invoke($this->agent, $this->prompt());
        $concepts = (new ReflectionMethod(GenericAssistant::class, 'getConcepts'))->invoke($this->agent);
        $this->expectException(TemplateRendererRuntimeError::class);
        $concepts[0]->resolve(['printout']);
    }

    /**
     * Partial configuration rendering still propagates errors from registered resolvers.
     */
    public function testAgentDoesNotSuppressInvalidKnownPlaceholders() : void
    {
        $config = $this->configuration();
        $config->setProperty('class', DataPrintoutConcept::class);
        $config->setProperty('template', '[#=NonexistentPrintoutTestFormula()#]');
        $this->agent->importUxonObject(new UxonObject(['concepts' => ['printout' => $config]]));
        $this->expectException(TemplateRendererRuntimeError::class);
        (new ReflectionMethod(GenericAssistant::class, 'initConcepts'))->invoke($this->agent, $this->prompt());
    }

    /**
     * A missing caller input must fail explicitly instead of filtering on a literal placeholder.
     */
    public function testRejectsUnresolvedDataSheetPlaceholdersWhenPromptHasNoInput() : void
    {
        $config = $this->configuration();
        $config->setProperty('class', DataPrintoutConcept::class);
        $this->agent->importUxonObject(new UxonObject(['concepts' => ['printout' => $config]]));
        (new ReflectionMethod(GenericAssistant::class, 'initConcepts'))->invoke(
            $this->agent,
            $this->createStub(AiPromptInterface::class)
        );
        $concepts = (new ReflectionMethod(GenericAssistant::class, 'getConcepts'))->invoke($this->agent);

        $this->expectException(AiConceptConfigurationError::class);
        $this->expectExceptionMessage('Resolve caller placeholders in data_sheet');
        $concepts[0]->resolve(['printout']);
    }

    /**
     * Supplies an input row without starting an agent or loading a page.
     *
     * @return AiPromptInterface
     */
    private function prompt() : AiPromptInterface
    {
        $input = DataSheetFactory::createFromObject($this->object);
        $input->getColumns()->addFromExpression('UID');
        $input->addRow(['UID' => 'selected-id']);
        $prompt = $this->createStub(AiPromptInterface::class);
        $prompt->method('hasInputData')->willReturn(true);
        $prompt->method('getInputData')->willReturn($input);
        return $prompt;
    }

    /**
     * Builds a bounded data sheet definition with a caller-provided filter.
     *
     * @return UxonObject
     */
    private function configuration() : UxonObject
    {
        return new UxonObject([
            'data_sheet' => [
                'object_alias' => $this->object->getAliasWithNamespace(),
                'columns' => [['attribute_alias' => 'NAME'], ['attribute_alias' => 'DESCRIPTION']],
                'filters' => [
                    'operator' => 'AND',
                    'conditions' => [['expression' => 'UID', 'comparator' => '==', 'value' => '[#~input:UID#]']]
                ],
                'rows_limit' => 10,
                'rows_offset' => 2
            ],
            'template' => "## [#~data:NAME#]\n[#~data:DESCRIPTION#]"
        ]);
    }

    /**
     * Creates the concept after the caller has resolved its filter placeholders.
     *
     * @param UxonObject $config
     * @return DataPrintoutConcept
     */
    private function concept(UxonObject $config) : DataPrintoutConcept
    {
        $renderer = new BracketHashStringTemplateRenderer($this->workbench);
        $renderer->addPlaceholder(new ArrayPlaceholders(['UID' => 'selected-id'], '~input:'));
        $renderer->setIgnoreUnknownPlaceholders(true);
        return new DataPrintoutConcept(
            $this->agent, $this->prompt(), 'printout', UxonObject::fromJson($renderer->render($config->toJson()))
        );
    }

    /**
     * Replaces the external data read while retaining real sheets, filters and row placeholders.
     *
     * @param array<array<string,mixed>> $rows
     * @param int $reads
     * @return void
     */
    private function source(array $rows, int &$reads) : void
    {
        $this->workbench->eventManager()->addListener(
            OnBeforeReadDataEvent::getEventName(),
            function (OnBeforeReadDataEvent $event) use ($rows, &$reads) : void {
                ++$reads;
                self::assertSame(10, $event->getLimit());
                self::assertSame(2, $event->getOffset());
                $filters = $event->getDataSheet()->getFilters()->exportUxonObject()->toArray();
                self::assertSame('selected-id', $filters['conditions'][0]['value']);
                $event->getDataSheet()->removeRows()->addRows($rows);
                $event->preventRead(true);
                $this->workbench->eventManager()->dispatch(new OnReadDataEvent(
                    $event->getDataSheet(), $event->getLimit(), $event->getOffset(), count($rows)
                ));
            }
        );
    }
}
