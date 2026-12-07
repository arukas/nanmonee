<?php

return [

    // Node releases are built once by CI and published as assets of the node
    // repository's GitHub release, so a download directory follows from the
    // version alone. An operator can still name a different directory per
    // release when a build lives on a mirror; these coordinates only supply
    // the default.
    'github' => [
        'owner' => env('NODE_RELEASE_GITHUB_OWNER', 'arukas'),
        'repository' => env('NODE_RELEASE_GITHUB_REPOSITORY', 'nanmonee-node'),
        'tag_prefix' => env('NODE_RELEASE_GITHUB_TAG_PREFIX', 'node-v'),
    ],

];
