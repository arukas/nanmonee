<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One fixed binary version an administrator has approved for deployment.
 *
 * The panel never builds a release: it records the version, where the signed
 * artifacts live and the digest a host's updater must see before it replaces
 * anything. Without a stored digest an updater would install whatever the URL
 * happened to serve, so the digests are the contract.
 *
 * @property int $id
 * @property string $version
 * @property string $download_base
 * @property string $node_sha256
 * @property string $updater_sha256
 * @property string $nodectl_sha256
 * @property string|null $notes
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Vps> $vps
 * @property-read int|null $vps_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereDownloadBase($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereNodeSha256($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereNodectlSha256($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereNotes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereUpdaterSha256($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeRelease whereVersion($value)
 * @mixin \Eloquent
 */
#[Fillable(['version', 'download_base', 'node_sha256', 'updater_sha256', 'nodectl_sha256', 'notes', 'is_active'])]
class NodeRelease extends Model
{
    /** The one artifact layout the updater understands. */
    public const array ARTIFACTS = [
        'nanmonee-node' => 'node_sha256',
        'nanmonee-node-updater' => 'updater_sha256',
        'nanmonee-nodectl' => 'nodectl_sha256',
    ];

    /**
     * A version is a release tag suffix: dotted digits with an optional build
     * suffix, matching what the agent reports and the handshake accepts.
     */
    public const string VERSION_PATTERN = '/\A\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?\z/D';

    /**
     * The download directory of a release published by the node repository's CI.
     *
     * Every release tag is `node-v<version>` and carries the three artifacts as
     * assets, so the directory is a function of the version. An operator only
     * has to type it when a build lives somewhere else.
     */
    public static function githubReleasesUrl(): string
    {
        $github = config('node-release.github');

        return sprintf('https://github.com/%s/%s/releases', $github['owner'], $github['repository']);
    }

    public static function githubApiUrl(): string
    {
        $github = config('node-release.github');

        return sprintf('https://api.github.com/repos/%s/%s/releases', $github['owner'], $github['repository']);
    }

    public static function githubDownloadBase(string $version): string
    {
        $github = config('node-release.github');

        return sprintf(
            'https://github.com/%s/%s/releases/download/%s%s',
            $github['owner'],
            $github['repository'],
            $github['tag_prefix'],
            $version,
        );
    }

    public function vps(): HasMany
    {
        return $this->hasMany(Vps::class);
    }

    /**
     * The absolute URL of one artifact. The base never ends with a slash and is
     * validated as https + host, so concatenation cannot escape the origin.
     */
    public function artifactUrl(string $name): string
    {
        return $this->download_base.'/'.$name;
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
