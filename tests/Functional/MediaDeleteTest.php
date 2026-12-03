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

use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\CoversNothing;
use Sulu\Bundle\MediaBundle\Collection\Manager\CollectionManagerInterface;
use Sulu\Bundle\MediaBundle\Entity\Collection;
use Sulu\Bundle\MediaBundle\Entity\CollectionType;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Media\Manager\MediaManagerInterface;
use Sulu\Bundle\ReferenceBundle\Domain\Repository\ReferenceRepositoryInterface;
use Sulu\Bundle\SecurityBundle\Entity\Role;
use Sulu\Bundle\SecurityBundle\System\SystemStoreInterface;
use Sulu\Bundle\TrashBundle\Domain\Repository\TrashItemRepositoryInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Mcp\UserInterface\Mcp\Tool\Media\MediaDeleteTool;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * sulu_media_delete against the real MediaManager, reference index and trash: the admin's
 * MediaController::deleteAction() is the behaviour it mirrors.
 */
#[CoversNothing]
final class MediaDeleteTest extends FunctionalTestCase
{
    private const ALL_GRANTED = [
        PermissionTypes::VIEW => true, PermissionTypes::ADD => true, PermissionTypes::EDIT => true,
        PermissionTypes::DELETE => true, PermissionTypes::ARCHIVE => true, PermissionTypes::LIVE => true,
        PermissionTypes::SECURITY => true,
    ];

    private PermissionFixtureBuilder $permissions;

    protected function setUp(): void
    {
        parent::setUp();

        $container = self::getContainer();
        $this->permissions = new PermissionFixtureBuilder(
            $this->entityManager,
            $container->get('sulu_security.mask_converter'),
            $container->get('security.token_storage'),
            $container->get(SystemStoreInterface::class),
        );
    }

    public function testDeletesTheMediaAndMovesItToTheTrash(): void
    {
        $mediaId = $this->uploadMedia($this->createCollection());
        $this->authenticateMediaEditor();

        $result = $this->tool()->deleteMedia($mediaId);

        self::assertArrayNotHasKey('error', $result, (string) ($result['error'] ?? ''));
        self::assertTrue($result['deleted'] ?? false);

        $this->entityManager->clear();
        self::assertNull($this->entityManager->find(MediaInterface::class, $mediaId));

        /** @var TrashItemRepositoryInterface $trashItemRepository */
        $trashItemRepository = self::getContainer()->get('sulu_trash.trash_item_repository');
        self::assertNotNull(
            $trashItemRepository->findOneBy(['resourceKey' => MediaInterface::RESOURCE_KEY, 'resourceId' => (string) $mediaId]),
            'The admin moves a deleted media to the trash, where it can be restored. The tool must do the same.',
        );
    }

    public function testRefusesAMediaThatContentReferencesUnlessForced(): void
    {
        $mediaId = $this->uploadMedia($this->createCollection());
        $this->referenceFromPage($mediaId);
        $this->authenticateMediaEditor();

        $refused = $this->tool()->deleteMedia($mediaId);

        self::assertSame(\sprintf('Media %d is still used by 1 resource(s), so it was not deleted.', $mediaId), $refused['error'] ?? null);
        self::assertSame([['resourceKey' => 'pages', 'id' => 'page-uuid', 'title' => 'Homepage']], $refused['referencingResources'] ?? null);
        self::assertNotNull($this->entityManager->find(MediaInterface::class, $mediaId));

        $forced = $this->tool()->deleteMedia($mediaId, force: true);

        self::assertTrue($forced['deleted'] ?? false, (string) ($forced['error'] ?? ''));
    }

    public function testACollectionAclDenyKeepsTheMedia(): void
    {
        $collectionId = $this->createCollection();
        $mediaId = $this->uploadMedia($collectionId);

        $role = $this->authenticateMediaEditor();
        $this->permissions->objectAcl(Collection::class, $collectionId, $role, [
            ...self::ALL_GRANTED,
            PermissionTypes::DELETE => false,
        ]);

        try {
            $this->tool()->deleteMedia($mediaId);
            self::fail('A per-collection deny of DELETE must stop the deletion.');
        } catch (ToolCallException) {
        }

        $this->entityManager->clear();
        self::assertNotNull($this->entityManager->find(MediaInterface::class, $mediaId));
    }

    private function tool(): MediaDeleteTool
    {
        /** @var MediaDeleteTool $tool */
        $tool = self::getContainer()->get(MediaDeleteTool::class);

        return $tool;
    }

    private function authenticateMediaEditor(): Role
    {
        $role = $this->permissions->role('MediaEditor', ['sulu.media.collections' => self::ALL_GRANTED]);
        $this->permissions->authenticate($this->permissions->user('media-editor', $role));

        return $role;
    }

    private function createCollection(): int
    {
        $type = (new CollectionType())->setName('Default')->setKey('collection.default');
        $this->entityManager->persist($type);
        $this->entityManager->flush();

        /** @var CollectionManagerInterface $collectionManager */
        $collectionManager = self::getContainer()->get('sulu_media.collection_manager');

        return $collectionManager->save(['locale' => 'en', 'title' => 'Images', 'type' => ['id' => $type->getId()]], null)->getId();
    }

    private function uploadMedia(int $collectionId): int
    {
        $directory = \sys_get_temp_dir() . '/sulu-mcp-media-delete-test';
        $filesystem = new Filesystem();
        $filesystem->mkdir($directory);

        try {
            $path = $directory . '/image.png';
            $image = \imagecreatetruecolor(10, 10);
            \assert(false !== $image);
            \imagepng($image, $path);

            /** @var MediaManagerInterface $mediaManager */
            $mediaManager = self::getContainer()->get(MediaManagerInterface::class);

            return $mediaManager->save(
                new UploadedFile($path, 'image.png', 'image/png', test: true),
                ['collection' => $collectionId, 'locale' => 'en', 'title' => 'Image'],
                null,
            )->getId();
        } finally {
            $filesystem->remove($directory);
        }
    }

    private function referenceFromPage(int $mediaId): void
    {
        /** @var ReferenceRepositoryInterface $referenceRepository */
        $referenceRepository = self::getContainer()->get('sulu_reference.reference_repository');

        // one row per locale: the tool must list the page once
        foreach (['en', 'de'] as $locale) {
            $referenceRepository->add($referenceRepository->create(
                MediaInterface::RESOURCE_KEY,
                (string) $mediaId,
                'pages',
                'page-uuid',
                $locale,
                'Homepage',
                'admin',
                'image',
            ));
        }
        $referenceRepository->flush();
    }
}
