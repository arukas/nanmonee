<?php

namespace App\Services;

use App\Models\Vps;
use RuntimeException;

/**
 * Builds the install script for the root-side updater of one VPS.
 *
 * The panel never ships the binaries: a release is a fixed, already-published
 * set of files an operator placed on the host. This script only writes the
 * owner-only config and enables the timer, so re-running it is a token rotation
 * rather than a rebuild.
 */
class VpsUpdaterInstallScript
{
    public function make(Vps $vps, string $token, string $panelUrl): string
    {
        $template = rtrim((string) file_get_contents(resource_path('deploy/vps-updater-install.sh')));
        $script = str_replace(
            ['__VPS_ID__', '__TOKEN__', '__PANEL_URL__'],
            [(string) $vps->id, $token, $panelUrl],
            $template,
            $replacements,
        );

        // A placeholder that no longer exists would ship a script whose config
        // never matches the panel, and the timer would fail silently every run.
        throw_unless($replacements === 3, RuntimeException::class, '升级器安装脚本的占位符与模板不一致。');

        return $script."\n";
    }
}
