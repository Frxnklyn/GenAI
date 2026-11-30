<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\Widgets;

use axenox\GenAI\GenAIApp;
use axenox\GenAI\Widgets\AIChat;
use exface\Core\CommonLogic\ContextManager;
use exface\Core\CommonLogic\Model\Attribute;
use exface\Core\CommonLogic\Model\MetaObject;
use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Selectors\AppSelector;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\CommonLogic\Workbench;
use exface\Core\Factories\UiPageFactory;
use exface\Core\Widgets\InputCustom;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Covers AIChat rendering and toolbar configuration.
 */
final class AIChatToolbarTest extends TestCase
{
    /**
     * Verifies that a read-only context attribute does not block prompts.
     */
    public function testNonEditableContextDoesNotDisableChat() : void
    {
        $workbench = $this->createWorkbench();
        $object = new MetaObject(new Model($workbench));
        $attribute = new Attribute($object, 'Context identifier', 'CONTEXT_ID');
        $attribute->setEditable(false);
        $object->addAttribute($attribute);

        $chat = new AIChat(UiPageFactory::createEmpty($workbench));
        $chat->setMetaObject($object);
        $chat->importUxonObject(new UxonObject(['attribute_alias' => 'CONTEXT_ID']));
        self::assertFalse($chat->getAttribute()->isEditable());
        self::assertFalse($chat->isDisabled());

        $chat->importUxonObject(new UxonObject(['disabled' => true]));
        self::assertTrue($chat->isDisabled());

        $chat->importUxonObject(new UxonObject(['disabled' => false, 'readonly' => true]));
        self::assertTrue($chat->isDisabled());
    }

    /**
     * Verifies that enable and disable scripts target the chat after UXON assigns its ID.
     */
    public function testSubmitStateScriptsUseConfiguredWidgetId() : void
    {
        $chat = new AIChat(UiPageFactory::createEmpty($this->createWorkbench()));
        $chat->importUxonObject(new UxonObject(['id' => 'log_chat', 'disabled' => true]));

        self::assertTrue($chat->isDisabled());
        self::assertStringContainsString('document.getElementById("log_chat_deepchat")', $chat->getScriptToDisable());
        self::assertStringContainsString('document.getElementById("log_chat_deepchat")', $chat->getScriptToEnable());
    }

    public function testIntroRendersMultilineMarkdownAsOneNote() : void
    {
        $chat = new AIChat(UiPageFactory::createEmpty($this->createWorkbench()));
        $getIntro = new \ReflectionMethod(AIChat::class, 'getIntroMessage');
        self::assertSame(['text' => ''], json_decode($getIntro->invoke($chat), true, 512, JSON_THROW_ON_ERROR));

        $chat->importUxonObject(new UxonObject(['intro_message' => "---\r\n\r\nYou're ready.\r\n\r\n- Try **this** & see."]));
        self::assertSame(
            ['text' => "> [!NOTE]\n>\n> ---\n> \n> You're ready.\n> \n> - Try **this** & see."],
            json_decode($getIntro->invoke($chat), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testConfiguredCaptionIsVisibleUnlessExplicitlyHidden() : void
    {
        $page = UiPageFactory::createEmpty($this->createWorkbench());
        $visible = new AIChat($page);
        $visible->importUxonObject(new UxonObject(['caption' => 'Agent Designer']));
        self::assertSame('Agent Designer', $visible->getCaption());
        self::assertFalse($visible->getHideCaption() === true);

        $hidden = new AIChat($page);
        $hidden->importUxonObject(new UxonObject(['caption' => 'Agent Designer', 'hide_caption' => true]));
        self::assertTrue($hidden->getHideCaption());
    }

    #[DataProvider('toolbarConfigurations')]
    public function testChatButtonsFollowUxonConfiguration(array $uxon, array $aliases) : void
    {
        $chat = new AIChat(UiPageFactory::createEmpty($this->createWorkbench()));
        $chat->importUxonObject(new UxonObject($uxon));

        self::assertSame($aliases !== [], $chat->hasToolbars());
        $buttons = $chat->hasToolbars() ? $chat->getToolbarMain()->getButtons() : [];
        self::assertSame($aliases, array_map(static fn ($button) => $button->getActionAlias(), $buttons));
        foreach ($buttons as $button) {
            self::assertSame($chat, $button->getInputWidget());
        }
    }

    public static function toolbarConfigurations() : iterable
    {
        yield 'default' => [[], ['exface.Core.CustomFacadeScript', 'axenox.GenAI.AiConversationRateDialog']];
        yield 'only rate' => [['allow_to_start_new_conversation' => false], ['axenox.GenAI.AiConversationRateDialog']];
        yield 'only new conversation' => [['allow_to_rate_conversation' => false], ['exface.Core.CustomFacadeScript']];
        yield 'neither' => [['allow_to_start_new_conversation' => false, 'allow_to_rate_conversation' => false], []];
        yield 'custom buttons before flags' => [[
            'buttons' => [['caption' => 'Help', 'action_alias' => 'exface.Core.ShowUrl']],
            'allow_to_start_new_conversation' => false,
            'allow_to_rate_conversation' => false
        ], ['exface.Core.ShowUrl']];
    }

    public function testInputCustomExposesConfiguredToolbarAsChild() : void
    {
        $input = new InputCustom(UiPageFactory::createEmpty($this->createWorkbench()));
        self::assertFalse($input->hasToolbars());
        $input->importUxonObject(new UxonObject([
            'toolbars' => [['buttons' => [['caption' => 'Help']]]]
        ]));
        $toolbar = $input->getToolbarMain();
        self::assertSame('Toolbar', $toolbar->getWidgetType());
        self::assertContains($toolbar, iterator_to_array($input->getChildren()));
        self::assertSame($input, $toolbar->getButton(0)->getInputWidget());
    }

    /**
     * Verifies the localized toolbar and picker configuration.
     */
    public function testBuiltInButtonsUseTheSessionLanguage() : void
    {
        $workbench = $this->createWorkbench('de_DE');
        // Use the checkout's dictionaries even when GenAI is not installed under vendor.
        $app = new class(new AppSelector($workbench, 'axenox.GenAI')) extends GenAIApp {
            /**
             * {@inheritDoc}
             * @see GenAIApp::getDirectoryAbsolutePath()
             * @return string
             */
            public function getDirectoryAbsolutePath() : string
            {
                return dirname(__DIR__, 4);
            }
        };
        (new ReflectionProperty(Workbench::class, 'running_apps_selectors'))->setValue($workbench, ['axenox.GenAI' => $app]);
        $chat = new AIChat(UiPageFactory::createEmpty($workbench));
        $chat->importUxonObject(new UxonObject(['agent_alias' => 'axenox.GenAI.Example']));
        self::assertTrue($chat->hasToolbars());
        [$new, $continue, $rate] = $chat->getToolbarMain()->getButtons();
        self::assertSame('Neuer Chat', $new->getCaption());
        self::assertSame('Chat laden', $continue->getCaption());
        self::assertSame('Bewerten', $rate->getCaption());
        self::assertSame('Einen neuen Chat starten, ohne die aktuelle Unterhaltung zu löschen.', $new->getHint(false));
        self::assertSame('Ihre gespeicherten Unterhaltungen mit diesem Agenten anzeigen.', $continue->getHint(false));
        self::assertSame('Diese Unterhaltung bewerten oder die vorhandene Bewertung bearbeiten.', $rate->getHint(false));

        $action = (new ReflectionProperty(\exface\Core\Widgets\Button::class, 'action_uxon'))->getValue($continue)->toArray();
        self::assertSame('Chat laden', $action['widget']['caption']);
        self::assertSame(
            ['Chat laden'],
            array_column($action['widget']['buttons'], 'caption')
        );
        self::assertSame(
            [
                'Die ausgewählte Unterhaltung in diesen Chat laden.'
            ],
            array_column($action['widget']['buttons'], 'hint')
        );
        $columns = array_column($action['widget']['widgets'][0]['columns'], null, 'attribute_alias');
        self::assertSame('Nachr.', $columns['AI_MESSAGE__UID:COUNT']['caption']);
        self::assertSame('Anzahl der Nachrichten in dieser Unterhaltung.', $columns['AI_MESSAGE__UID:COUNT']['hint']);
    }

    /**
     * Verifies that the toolbar uses the same button instances as the public getters.
     */
    public function testToolbarReusesButtonsRequestedBeforeInitialization() : void
    {
        $chat = new AIChat(UiPageFactory::createEmpty($this->createWorkbench()));
        $chat->importUxonObject(new UxonObject(['agent_alias' => 'axenox.GenAI.Example']));
        $buttons = [
            $chat->getButtonToStartNewConversation(),
            $chat->getButtonToContinueConversation(),
            $chat->getButtonToRateConversation(),
        ];

        self::assertTrue($chat->hasToolbars());
        self::assertSame($buttons, $chat->getToolbarMain()->getButtons());
        self::assertSame($buttons[2], $chat->getButtonToRateConversation());
    }

    /**
     * Verifies that requesting a disabled button does not add a toolbar.
     */
    public function testRequestingDisabledButtonDoesNotEnableToolbar() : void
    {
        $chat = new AIChat(UiPageFactory::createEmpty($this->createWorkbench()));
        $chat->importUxonObject(new UxonObject([
            'allow_to_start_new_conversation' => false,
            'allow_to_rate_conversation' => false,
        ]));

        self::assertSame($chat, $chat->getButtonToStartNewConversation()->getInputWidget());
        self::assertFalse($chat->hasToolbars());
    }

    /**
     * Verifies that a fresh page can resolve the rating button before rendering the toolbar.
     */
    public function testFreshPageCanResolveRatingButtonById() : void
    {
        $page = UiPageFactory::createEmpty($this->createWorkbench());
        $chat = new AIChat($page);
        $rateId = $chat->getButtonToRateConversation()->getId();
        $chat->hasToolbars();

        $freshPage = UiPageFactory::createEmpty($this->createWorkbench());
        $freshChat = new AIChat($freshPage);
        $button = $freshPage->getWidget($rateId, $freshChat);

        self::assertSame('axenox.GenAI.AiConversationRateDialog', $button->getActionAlias());
        self::assertSame($freshChat->getButtonToRateConversation(), $button);
    }

    /**
     * Creates a Workbench fixture with the given session locale.
     *
     * @param string $locale
     * @return Workbench
     */
    private function createWorkbench(string $locale = 'en_US') : Workbench
    {
        $workbench = new Workbench([
            'SERVER.INSTALLATION_NAME' => 'chat-toolbar-test',
            'WIDGET.BUTTON.HIDDEN_IF_ACCESS_DENIED' => true
        ]);
        (new ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, new Model($workbench));
        (new ReflectionProperty(Workbench::class, 'context'))->setValue($workbench, new ContextManager($workbench));
        $workbench->getContext()->getScopeSession()->setSessionLocale($locale);
        return $workbench;
    }
}
