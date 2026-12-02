<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Models\Banner;

/** GET /v1/banners: the home page's banners that are switched on, in staff order. */
final class BannerController
{
    public function __construct(private readonly Banner $banners)
    {
    }

    public function index(Request $request): Response
    {
        return Response::data(array_map(static fn (array $banner): array => [
            'id' => $banner['id'],
            'image' => $banner['image'],
            'title' => $banner['title'],
            'text' => $banner['text'],
            'button_label' => $banner['button_label'],
            'link' => $banner['link'],
        ], $this->banners->all(true)));
    }
}
