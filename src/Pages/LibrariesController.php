<?php

declare(strict_types=1);

namespace Mk\Framework\Pages;

use Mk\Framework\Controller;

final class LibrariesController extends Controller
{
    public function handle(): void
    {
        $this->render('libraries/index', [
            'layout' => $this->layout([
                'title' => 'Libraries',
                'title_key' => 'libraries.title',
                'page' => 'libraries',
                'hide_footer' => true,
            ]),
        ]);
    }
}
