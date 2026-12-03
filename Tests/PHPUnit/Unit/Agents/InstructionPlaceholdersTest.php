<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Agents;

use axenox\GenAI\AI\Agents\GenericAssistant;
use axenox\GenAI\AI\Concepts\MockConcept;
use axenox\GenAI\AI\Skills\GenericSkill;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use axenox\GenAI\Interfaces\AiPromptInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use PHPUnit\Framework\TestCase;

/**
 * Verifies Markdown editor escapes do not escape the first heading inserted by a concept.
 */
class InstructionPlaceholdersTest extends TestCase
{
    /**
     * Resolves escaped and plain placeholders without changing other Markdown or concept content.
     */
    public function testRendersConceptHeadingsInAgentInstructions() : void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $agent = new GenericAssistant(
            new AiAgentSelector($workbench, GenericAssistant::class),
            new UxonObject([
                'instructions' => "\\# Literal heading\n\n\\[#context#]\n\n[#context#]",
                'concepts' => [
                    'context' => ['class' => MockConcept::class, 'value' => "## Context\n\n\\# Literal content"]
                ]
            ])
        );

        self::assertSame(
            "\\# Literal heading\n\n## Context\n\n\\# Literal content\n\n## Context\n\n\\# Literal content",
            $agent->renderSystemPrompt($this->createStub(AiPromptInterface::class))
        );
    }

    /**
     * Sample prompts use the same placeholder handling as persisted agent instructions.
     */
    public function testRendersConceptHeadingsInSampleInstructions() : void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $agent = new GenericAssistant(
            new AiAgentSelector($workbench, GenericAssistant::class),
            new UxonObject([
                'instructions' => 'Original instructions',
                'sample_system_prompt' => "\\[#context#]",
                'concepts' => [
                    'context' => ['class' => MockConcept::class, 'value' => '# Sample context']
                ]
            ])
        );

        self::assertSame(
            '# Sample context',
            $agent->renderSystemPrompt($this->createStub(AiPromptInterface::class))
        );
    }

    /**
     * Skill-local concepts retain their headings and deliberately escaped Markdown.
     */
    public function testRendersConceptHeadingsInSkillInstructions() : void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $agent = new GenericAssistant(new AiAgentSelector($workbench, GenericAssistant::class));
        $skill = new GenericSkill(
            $agent,
            $this->createStub(AiPromptInterface::class),
            'skill',
            new UxonObject([
                'instructions' => "\\# Literal heading\n\n\\[#context#]\n\n[#context#]",
                'concepts' => [
                    'context' => ['class' => MockConcept::class, 'value' => "## Skill context\n\n\\# Literal content"]
                ]
            ])
        );

        self::assertSame(
            "\\# Literal heading\n\n## Skill context\n\n\\# Literal content\n\n## Skill context\n\n\\# Literal content",
            $skill->getInstructions()
        );
    }
}
