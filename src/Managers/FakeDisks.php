<?php

namespace Bit16\EasyMultitenancy\Managers;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\Filesystem as Files;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;

/**
 * Disks replaced with Storage::fake() (in tests) stay fakes when the context
 * changes, instead of becoming the real disks again: each context (a tenant,
 * or "" central) gets its own folder next to the fake's, and the context the
 * disk was faked in uses the fake itself.
 *
 * @internal
 */
class FakeDisks
{
    /**
     * The faked disks, by name: the folder of the fake, the context it was
     * created in, and the fake of each context.
     *
     * @var array<string, array{root: string, origin: string, config: array<string, mixed>, fakes: array<string, Filesystem>}>
     */
    protected array $disks = [];

    /**
     * Give a disk the fake of a context, when the disk is a fake. $from is
     * the context the resolved disks belong to, $folder the folder of the
     * new context. Returns whether the disk is a fake.
     */
    public function switch(string $disk, string $from, string $context, string $folder): bool
    {
        $manager = Storage::getFacadeRoot();
        $resolved = (fn () => $this->disks[$disk] ?? null)->call($manager);
        $record = $this->disks[$disk] ?? null;

        // Faked again, or forgotten, since the last change.
        if ($record !== null && ($record['fakes'][$from] ?? null) !== $resolved) {
            $record = null;
        }

        if ($record === null) {
            unset($this->disks[$disk]);

            if (! $resolved instanceof FilesystemAdapter || ! $this->isFake($disk, $resolved)) {
                return false;
            }

            $record = [
                'root' => (string) $resolved->getConfig()['root'],
                'origin' => $from,
                'config' => $resolved->getConfig(),
                'fakes' => [$from => $resolved],
            ];

            // Storage::fake() starts empty, persistentFake() keeps its files;
            // only the former builds temporary URLs.
            if ((fn () => $this->temporaryUrlCallback)->call($resolved) !== null) {
                (new Files())->deleteDirectory($this->contextsRoot($record['root']));
            }
        }

        $fake = $this->fakeOf($record, $context, $folder);

        $this->disks[$disk] = $record;
        $manager->set($disk, $fake);

        return true;
    }

    /**
     * The fake of the central context of a faked disk, or null.
     */
    public function central(string $disk): ?Filesystem
    {
        if (! isset($this->disks[$disk])) {
            return null;
        }

        return $this->fakeOf($this->disks[$disk], '', 'central');
    }

    /**
     * Whether the disk is a fake made by Storage::fake() or persistentFake().
     */
    public function isFake(string $disk, FilesystemAdapter $resolved): bool
    {
        $root = $resolved->getConfig()['root'] ?? null;
        $fakeRoot = storage_path('framework/testing/disks/'.$disk);

        return is_string($root) && ($root === $fakeRoot || preg_match('#^'.preg_quote($fakeRoot, '#').'_test_\w+$#', $root) === 1);
    }

    /**
     * The fake of a context of a faked disk, created the first time.
     *
     * @param  array{root: string, origin: string, config: array<string, mixed>, fakes: array<string, Filesystem>}  $record
     */
    protected function fakeOf(array &$record, string $context, string $folder): Filesystem
    {
        if (! isset($record['fakes'][$context])) {
            // Next to the fake, not inside it: the context it was made in
            // must not see the files of the others.
            $fake = Storage::createLocalDriver(array_merge($record['config'], [
                'root' => $this->contextsRoot($record['root']).'/'.$folder,
            ]));

            $origin = $record['fakes'][$record['origin']];
            [$urls, $uploadUrls] = $origin instanceof FilesystemAdapter
                ? (fn () => [$this->temporaryUrlCallback, $this->temporaryUploadUrlCallback])->call($origin)
                : [null, null];

            if ($fake instanceof FilesystemAdapter) {
                if ($urls instanceof Closure) {
                    $fake->buildTemporaryUrlsUsing($urls);
                }

                if ($uploadUrls instanceof Closure) {
                    $fake->buildTemporaryUploadUrlsUsing($uploadUrls);
                }
            }

            $record['fakes'][$context] = $fake;
        }

        return $record['fakes'][$context];
    }

    /**
     * The folder of the fakes of the other contexts of a faked disk.
     */
    protected function contextsRoot(string $root): string
    {
        return $root.'__contexts';
    }
}
