<?php
namespace axenox\GenAI\Tests\PHPUnit\Unit\Common;

use axenox\GenAI\AI\Agents\GenericAssistant;
use axenox\GenAI\AI\Concepts\MockConcept;
use axenox\GenAI\AI\Skills\GenericSkill;
use axenox\GenAI\Common\Selectors\AiAgentSelector;
use axenox\GenAI\Interfaces\AiPromptInterface;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use PHPUnit\Framework\TestCase;

/**
 * Exercises shared Markdown escape cleanup through agent and skill instruction rendering.
 */
class MarkdownInstructionRenderingTest extends TestCase
{
    /**
     * Agent instructions recognize a configured placeholder whose tilde was escaped by an editor.
     */
    public function testAgentRendersPlaceholderWithEscapedTilde() : void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $agent = new GenericAssistant(
            new AiAgentSelector($workbench, GenericAssistant::class),
            new UxonObject([
                'instructions' => "\\[#\\~context#]",
                'concepts' => [
                    '~context' => ['class' => MockConcept::class, 'value' => '# Context']
                ]
            ])
        );

        self::assertSame('# Context', $agent->renderSystemPrompt($this->createStub(AiPromptInterface::class)));
    }

    /**
     * Skill instructions use the same sanitizer as agent instructions.
     */
    public function testSkillRendersPlaceholderWithEscapedTilde() : void
    {
        $workbench = new Workbench(['DEBUG.LIVE_CLASS_AUTOLOADER' => false]);
        $agent = new GenericAssistant(new AiAgentSelector($workbench, GenericAssistant::class));
        $skill = new GenericSkill(
            $agent,
            $this->createStub(AiPromptInterface::class),
            'skill',
            new UxonObject([
                'instructions' => "\\[#\\~context#]",
                'concepts' => [
                    '~context' => ['class' => MockConcept::class, 'value' => '# Skill context']
                ]
            ])
        );

        self::assertSame('# Skill context', $skill->getInstructions());
    }
}
