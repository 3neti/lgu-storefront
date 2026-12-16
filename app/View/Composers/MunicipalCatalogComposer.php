<?php

namespace App\View\Composers;

use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class MunicipalCatalogComposer
{
    public function compose(View $view): void
    {
        $products = DB::table('product_flat')
            ->select('sku', 'name', 'url_key', 'price')
            ->where('channel', core()->getCurrentChannel()->code)
            ->where('locale', app()->getLocale())
            ->where('status', 1)
            ->where('visible_individually', 1)
            ->where('sku', 'like', 'MAYOR-%')
            ->whereNotIn('sku', DB::table('permit_classifications')->select('code'))
            ->orderBy('sku')
            ->get();

        $groups = $products->groupBy(function ($product): string {
            return explode(': ', str_replace('Mayor’s Permit Fee — ', '', $product->name), 2)[0];
        });

        $view->with('permitGroups', $groups);
    }
}
