<?php

namespace App\Http\Controllers\Api\Agent;

use App\Models\CreditCard\Category;
use App\Models\User;
use App\Services\Agent\AgentAccountLinkService;
use App\Services\Agent\AgentAudit;
use App\Services\CreditCard\CardRecommendationService;
use App\Services\CreditCard\CategoryService;
use App\Services\CreditCard\CreditCardOverviewPageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chỉ ĐỌC, tái dùng đúng service của module /thetindung (không có công thức mới).
 */
class CreditCardController extends AgentController
{
    public function __construct(
        AgentAccountLinkService $links,
        private readonly CreditCardOverviewPageService $overview,
        private readonly CardRecommendationService $recommendations,
        private readonly CategoryService $categories,
        private readonly AgentAudit $audit,
    ) {
        parent::__construct($links);
    }

    public function overview(Request $request): JsonResponse
    {
        return $this->respond($request, 'credit_card.overview', fn (User $u) => $this->overview->forUser($u->id)['data']);
    }

    public function categories(Request $request): JsonResponse
    {
        return $this->respond($request, 'credit_card.categories', fn (User $u) => $this->categories->selectableFor($u->id)
            ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name])->values()->all());
    }

    public function recommend(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:1000000000000'],
            'category_id' => ['required', 'integer'],
        ]);

        return $this->respond($request, 'credit_card.recommend', function (User $u) use ($validated) {
            $usable = Category::query()->selectableBy($u->id)->whereKey((int) $validated['category_id'])->exists();

            return $usable
                ? $this->recommendations->recommend($u->id, (string) $validated['amount'], (int) $validated['category_id'])
                : null;
        });
    }

    private function respond(Request $request, string $action, callable $read): JsonResponse
    {
        $user = $this->linkedUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $data = $read($user);
        $this->audit->record($request->attributes->get('agent_client'), $action, $data === null ? 'not_found' : 'ok', $user->id,
            $request->input('channel'), $request->input('external_id'));

        return $data === null
            ? response()->json(['ok' => false, 'code' => 'not_found'], 404)
            : response()->json(['ok' => true, 'data' => $data]);
    }
}
