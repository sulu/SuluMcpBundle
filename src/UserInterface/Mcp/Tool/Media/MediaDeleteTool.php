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

namespace Sulu\Mcp\UserInterface\Mcp\Tool\Media;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Sulu\Bundle\MediaBundle\Entity\Collection;
use Sulu\Bundle\MediaBundle\Entity\MediaInterface;
use Sulu\Bundle\MediaBundle\Media\Exception\MediaNotFoundException;
use Sulu\Bundle\MediaBundle\Media\Manager\MediaManagerInterface;
use Sulu\Bundle\ReferenceBundle\Domain\Repository\ReferenceRepositoryInterface;
use Sulu\Component\Media\SystemCollections\SystemCollectionManagerInterface;
use Sulu\Component\Security\Authorization\PermissionTypes;
use Sulu\Mcp\Application\Error\ThrowableMessage;
use Sulu\Mcp\Application\Security\ToolPermissionCheckerInterface;
use Sulu\Mcp\Domain\Exception\PermissionDeniedException;
use Sulu\Mcp\Domain\Security\DangerousTool;
use Sulu\Mcp\Domain\Security\PermissionRequirement;
use Sulu\Mcp\Domain\Security\RequiresPermission;

/**
 * Deletes a media the way the admin does (`MediaController::deleteAction()`): it refuses media
 * that content still references unless the caller insists, and hands the removal to
 * MediaManager, which moves the media to the trash when the trash is enabled.
 *
 * @internal
 */
class MediaDeleteTool
{
    /**
     * The references listed in a refusal. The count is always the full one.
     */
    private const MAX_LISTED_REFERENCES = 20;

    public function __construct(
        private readonly MediaManagerInterface $mediaManager,
        private readonly ToolPermissionCheckerInterface $permissionChecker,
        private readonly ?ReferenceRepositoryInterface $referenceRepository = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'sulu_media_delete',
        title: 'Delete Media',
        description: 'Delete a media file by ID, with all its file versions and image formats. Media that content still references is refused, and the response lists the referencing resources: remove the media from them first, or pass force=true once the user confirmed deleting it anyway, which leaves those references pointing at nothing. When the trash is enabled the media moves there and an administrator can restore it; otherwise the deletion cannot be undone. Returns the id, resourceKey and deleted flag.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true, openWorldHint: false),
    )]
    #[DangerousTool('delete')]
    #[RequiresPermission(
        requirements: [
            new PermissionRequirement('sulu.media.collections', PermissionTypes::VIEW),
            new PermissionRequirement('sulu.media.collections', PermissionTypes::DELETE),
        ],
        objectResolved: true,
        discoveryContexts: ['sulu.media.collections'],
    )]
    public function deleteMedia(int $id, bool $force = false): array
    {
        try {
            try {
                $media = $this->mediaManager->getEntityById($id);
            } catch (MediaNotFoundException) {
                return [
                    'error' => \sprintf('Media %d not found.', $id),
                    'hint' => 'Verify the media id (use sulu_media_list). A media that was deleted already is gone or in the trash.',
                ];
            }

            $collection = $media->getCollection();
            if (SystemCollectionManagerInterface::COLLECTION_TYPE === $collection->getType()->getKey()) {
                $this->permissionChecker->check('sulu.media.system_collections', PermissionTypes::VIEW);
            }
            $this->permissionChecker->check(
                'sulu.media.collections',
                [PermissionTypes::VIEW, PermissionTypes::DELETE],
                null,
                Collection::class,
                $collection->getId(),
            );

            if (!$force) {
                $references = $this->referencingResources($id);
                if ([] !== $references) {
                    return [
                        'error' => \sprintf('Media %d is still used by %d resource(s), so it was not deleted.', $id, \count($references)),
                        'referencingResources' => \array_slice($references, 0, self::MAX_LISTED_REFERENCES),
                        'referencingResourcesCount' => \count($references),
                        'hint' => 'Remove the media from these resources first, or ask the user whether to delete it anyway and then retry with force=true.',
                    ];
                }
            }

            $this->mediaManager->delete($id, true);

            return [
                'success' => true,
                'id' => $id,
                'resourceKey' => MediaInterface::RESOURCE_KEY,
                'deleted' => true,
            ];
        } catch (PermissionDeniedException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        } catch (\Throwable $e) {
            return [
                'error' => \sprintf('Failed to delete media %d: %s', $id, ThrowableMessage::of($e)),
                'hint' => 'Verify the media id exists (use sulu_media_list).',
            ];
        }
    }

    /**
     * One entry per referencing resource, the same list the admin shows before it deletes a media.
     * The reference index keeps one row per locale and property, hence the deduplication.
     *
     * @return list<array{resourceKey: string, id: string, title: string}>
     */
    private function referencingResources(int $id): array
    {
        if (null === $this->referenceRepository) {
            return [];
        }

        $references = $this->referenceRepository->findFlatBy(
            [
                'resourceKey' => MediaInterface::RESOURCE_KEY,
                'resourceId' => (string) $id,
            ],
            [],
            ['referenceResourceKey', 'referenceResourceId', 'referenceTitle'],
            true,
        );

        $resources = [];
        foreach ($references as $reference) {
            if (!isset($reference['referenceResourceKey'], $reference['referenceResourceId'], $reference['referenceTitle'])) {
                continue;
            }

            $key = $reference['referenceResourceKey'] . '::' . $reference['referenceResourceId'];
            $resources[$key] ??= [
                'resourceKey' => $reference['referenceResourceKey'],
                'id' => $reference['referenceResourceId'],
                'title' => $reference['referenceTitle'],
            ];
        }

        return \array_values($resources);
    }
}
