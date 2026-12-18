<?php

namespace App\Http\CacheProfiles;

use Illuminate\Http\Request;
use Webkul\FPC\CacheProfiles\FullPageCacheProfile;

final class MunicipalStorefrontCacheProfile extends FullPageCacheProfile
{
    public function enabled(Request $request): bool
    {
        return ! $request->routeIs('shop.home.index') && parent::enabled($request);
    }
}
