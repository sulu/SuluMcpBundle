<?php

declare(strict_types=1);

/*
 * This file is part of Sulu.
 *
 * (c) Sulu GmbH
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Sulu\Mcp\Tests\Functional;

use PHPUnit\Framework\Attributes\CoversNothing;
use Sulu\Bundle\SecurityBundle\System\SystemStoreInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Mcp\UserInterface\Mcp\Tool\Snippet\SnippetCreateTool;

/**
 * Content is written in the locales of the webspaces, which is what the admin offers for
 * snippets, articles and categories. The test application keeps `sulu_core.locales`, the
 * languages of the administration interface, at English only, while its webspaces also
 * have German.
 */
#[CoversNothing]
final class ContentLocalesTest extends FunctionalTestCase
{
    private const ALL_GRANTED = [
        PermissionTypes::VIEW => true, PermissionTypes::ADD => true, PermissionTypes::EDIT => true,
        PermissionTypes::DELETE => true, PermissionTypes::ARCHIVE => true, PermissionTypes::LIVE => true,
        PermissionTypes::SECURITY => true,
    ];

    public function testTheAdminInterfaceLanguagesAreNarrowerThanTheWebspaceLocales(): void
    {
        self::assertSame(['en'], self::getContainer()->getParameter('sulu_core.locales'));
    }

    public function testAWebspaceLocaleThatIsNoAdminInterfaceLanguageIsAccepted(): void
    {
        $this->authenticateEditor();

        /** @var SnippetCreateTool $tool */
        $tool = self::getContainer()->get(SnippetCreateTool::class);

        $result = $tool->createSnippet('de', 'default', 'Deutscher Schnipsel');

        self::assertArrayNotHasKey('error', $result, (string) ($result['error'] ?? ''));
        self::assertTrue($result['success'] ?? false);
    }

    public function testAnUnknownLocaleIsRefusedWithTheWebspaceLocales(): void
    {
        $this->authenticateEditor();

        /** @var SnippetCreateTool $tool */
        $tool = self::getContainer()->get(SnippetCreateTool::class);

        $result = $tool->createSnippet('fr', 'default', 'Extrait français');

        self::assertSame('"fr" is not a locale of this site.', $result['error'] ?? null);
        self::assertSame('Use one of: en, de.', $result['hint'] ?? null);
    }

    private function authenticateEditor(): void
    {
        $container = self::getContainer();

        $builder = new PermissionFixtureBuilder(
            $this->entityManager,
            $container->get('sulu_security.mask_converter'),
            $container->get('security.token_storage'),
            $container->get(SystemStoreInterface::class),
        );

        $role = $builder->role('SnippetEditor', ['sulu.snippet.snippets' => self::ALL_GRANTED]);
        $builder->authenticate($builder->user('snippet-editor', $role, 'en', ['en', 'de']));
    }
}
