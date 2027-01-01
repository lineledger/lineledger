<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Api\ListConfig;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Resources\Api\V1\FundResource;
use App\Http\Resources\Api\V1\TrackingListResource;
use App\Models\Classification;
use App\Models\Fund;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * GET /classes, /locations and /funds: what a document line can be tracked
 * under, and so the ids its class_id, location_id and fund_id take. Read only;
 * the lists are kept under Settings → Lists in the web app.
 */
class TrackingListController extends ApiController
{
    use AppliesApiListFilters;

    public function classes(Request $request): AnonymousResourceCollection
    {
        $query = $this->applyApiListFilters(Classification::query(), $request, ListConfig::for('classes'));

        return TrackingListResource::collection($this->paginateApi($query, $request));
    }

    public function locations(Request $request): AnonymousResourceCollection
    {
        $query = $this->applyApiListFilters(Location::query(), $request, ListConfig::for('locations'));

        return TrackingListResource::collection($this->paginateApi($query, $request));
    }

    public function funds(Request $request): AnonymousResourceCollection
    {
        $query = $this->applyApiListFilters(Fund::query(), $request, ListConfig::for('funds'));

        return FundResource::collection($this->paginateApi($query, $request));
    }
}
