<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Widgets;

use axenox\GenAI\Widgets\AIChat;
use exface\Core\CommonLogic\ContextManager;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\UiPageFactory;
use PHPUnit\Framework\TestCase;
use exface\Core\Widgets\Button;
use ReflectionProperty;

/**
 * Covers the conversation picker's generated widget and action configuration.
 */
final class AIChatContinueConversationTest extends TestCase
{
    /**
     * Verifies that the picker can be enabled independently of other toolbar buttons.
     */
    public function testConfiguredChatCanOfferOnlyTheConversationPicker() : void
    {
        $chat = $this->createChat(true);
        self::assertTrue($chat->hasToolbars());
        $buttons = $chat->getToolbarMain()->getButtons();
        self::assertCount(1, $buttons);
        self::assertSame('exface.Core.ShowDialog', $buttons[0]->getActionAlias());

        self::assertFalse($this->createChat(false)->hasToolbars());
    }

    /**
     * Verifies the table configuration and the native action success flow.
     */
    public function testPickerUsesStandardActionsAndClosesOnActionSuccess() : void
    {
        $chat = $this->createChat(true);
        $action = $this->getPickerActionConfig($chat);
        $dialog = $action['widget'];
        self::assertCount(1, $dialog['buttons']);
        self::assertArrayNotHasKey('hide_close_button', $dialog);
        self::assertTrue($action['prefill_with_input_data']);
        [$table] = $dialog['widgets'];
        self::assertSame('DataTableResponsive', $table['widget_type']);
        self::assertSame('AI_AGENT__ALIAS_WITH_NS', $table['filters'][0]['attribute_alias']);
        self::assertContains(['attribute_alias' => 'TITLE'], $table['filters']);
        self::assertContains(['attribute_alias' => 'DATE', 'widget_type' => 'RangeFilter'], $table['filters']);
        self::assertSame(['STARTED_ON', 'TITLE', 'AI_MESSAGE__UID:COUNT'], array_column($table['columns'], 'attribute_alias'));
        self::assertSame(['attribute_alias' => 'STARTED_ON', 'direction' => 'DESC'], $table['sorters'][0]);
        self::assertContains(
            ['expression' => 'USER__USERNAME', 'comparator' => '==', 'value' => '=User()'],
            $table['lazy_loading_action']['filters']['conditions']
        );
        [$confirm] = $dialog['buttons'];
        self::assertSame('exface.Core.CustomFacadeScript', $confirm['action']['alias']);
        self::assertArrayNotHasKey('close_dialog_after_action_succeeds', $confirm);
        self::assertArrayNotHasKey('close_dialog', $confirm);
        self::assertArrayNotHasKey('id_space', $dialog);
        self::assertSame($table['id'], $confirm['input_widget_id']);
        self::assertStringContainsString('chat.setConversationId(requestData.rows[0].UID)', $confirm['action']['script']);
    }

    /**
     * Verifies that the picker relies on the dialog's native close behavior.
     */
    public function testPickerUsesNativeCloseWithoutAClosingScript() : void
    {
        $chat = $this->createChat(true);
        $dialogUxon = $this->getPickerActionConfig($chat)['widget'];
        self::assertArrayNotHasKey('close_button', $dialogUxon);
        self::assertStringNotContainsString('[#element_id:~dialog_close#]', $dialogUxon['buttons'][0]['action']['script']);
    }

    /**
     * Returns the picker configuration without resolving its modeled action.
     *
     * @param AIChat $chat
     * @return array<string, mixed>
     */
    private function getPickerActionConfig(AIChat $chat) : array
    {
        return (new ReflectionProperty(Button::class, 'action_uxon'))
            ->getValue($chat->getButtonToContinueConversation())
            ->toArray();
    }

    /**
     * Creates a chat fixture with only the picker optionally enabled.
     *
     * @param bool $allowContinue
     * @return AIChat
     */
    private function createChat(bool $allowContinue) : AIChat
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'chat-picker-test',
            'WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED' => true,
        ]);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, new Model($workbench));
        (new ReflectionProperty(Workbench::class, 'context'))->setValue($workbench, new ContextManager($workbench));
        $workbench->getContext()->getScopeSession()->setSessionLocale('en_US');
        $chat = new AIChat(UiPageFactory::createEmpty($workbench));
        $config = [
            'agent_alias' => 'axenox.GenAI.Example',
            'allow_to_start_new_conversation' => false,
            'allow_to_rate_conversation' => false,
        ];
        if (! $allowContinue) {
            $config['allow_to_continue_conversation'] = false;
        }
        $chat->importUxonObject(new UxonObject($config));
        return $chat;
    }
}
