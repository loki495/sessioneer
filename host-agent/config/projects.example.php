<?php

declare(strict_types=1);

/**
 * Project status page: which Dibs Group, repositories and session tags make up one project.
 * Copy to projects.php (gitignored; ids and paths are local to this machine) or point
 * PROJECTS_CONFIG_FILE at another file.
 *
 * Key:   a short project name.
 * label: shown on the card (default: the key).
 * area:  the Dibs area (GitHub Project) id.
 * group: the Dibs Group id inside that area; one project per group.
 * repos: absolute paths or ~/ paths of the main checkout. Sibling worktrees are found with
 *        `git worktree list`, so do not list them. A repo can belong to one project only.
 * tags:  extra names a session's `project <name>` tag may carry for this project (the key, the
 *        label and the repo directory names already match). An alias can belong to one project only.
 *
 * A Dibs Group with no entry here still gets a card, without the git section.
 */
return [
    'sessioneer' => [
        'label' => 'Sessioneer',
        'area' => 2,
        'group' => 19,
        'repos' => ['~/www/personal/sessioneer'],
        'tags' => ['sessioneer ui'],
    ],
];
