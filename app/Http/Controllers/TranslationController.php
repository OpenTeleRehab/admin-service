<?php

namespace App\Http\Controllers;

use App\Http\Resources\TranslationResource;
use App\Models\Language;
use App\Models\Localization;
use App\Models\Translation;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use OpenApi\Spec as OA;

class TranslationController extends Controller
{
    private const DEFAULT_LANG_CODE = 'en';
    private const TRANSLATION_KEY = 'key';

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/translation',
        tags: ['Translation'],
        summary: 'Lists translations',
        operationId: 'translationList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'filter_platform',
                in: 'query',
                description: 'Filter platform',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'search_value',
                in: 'query',
                description: ' Search value',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'page_size',
                in: 'query',
                description: 'Limit',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index(Request $request)
    {
        $filterPlatform = $request->input('filter_platform', Translation::ADMIN_PORTAL);
        $searchValue = $request->input('search_value');
        $filterValues = $request->input('filters');

        $languages = Language::where('code', '!=', self::DEFAULT_LANG_CODE)->get()->toArray();

        $filterIds = [];
        // TODO filter should apply only for visible columns (frontend grid).
        if ($searchValue && $filterValues) {
            $filterSearchIds = $this->getIdsFromSearchValues($searchValue, $languages, $filterPlatform);
            $filterValueIds = $this->getIdsFromFilterValues($filterValues, $languages, $filterPlatform);
            $filterIds = array_intersect($filterSearchIds, $filterValueIds) ?: [0];
        } elseif ($searchValue && !$filterValues) {
            $filterIds = $this->getIdsFromSearchValues($searchValue, $languages, $filterPlatform) ?: [0];
        } elseif (!$searchValue && $filterValues) {
            $filterIds = $this->getIdsFromFilterValues($filterValues, $languages, $filterPlatform) ?: [0];
        }

        if ($languages) {
            $localizationValues = [];
            foreach ($languages as $key => $language) {
                $localizationValues[$key] = '(SELECT value FROM localizations WHERE language_id = ' . $language['id'] . ' AND translation_id = translations.id LIMIT 1) AS `' . $language['code'] . '`';
            }
            $query = Translation::select('id', 'key', 'platform', 'value AS en', DB::raw(implode(',', $localizationValues)));
        } else {
            $query = Translation::select('id', 'key', 'platform', 'value AS en');
        }

        if ($filterIds) {
            $query->whereIn('id', $filterIds);
        } else {
            $query->where('platform', '=', $filterPlatform);
        }

        /** @var \Illuminate\Pagination\LengthAwarePaginator $translations */
        $translations = $query->paginate((int) $request->input('page_size'));

        $info = [
            'current_page' => $translations->currentPage(),
            'total_count' => $translations->total(),
            'ids' => $filterIds
        ];

        return [
            'success' => true,
            'data' => $translations->getCollection()->toArray(),
            'info' => $info,
        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param string $platform
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    #[OA\Operation\Get(
        path: '/api/translation/i18n/{platform}',
        tags: ['Translation'],
        summary: 'Get i18n translations',
        operationId: 'getTranslationByPlateform',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'platform',
                in: 'path',
                description: 'Platform',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'lang',
                in: 'query',
                description: ' Language id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getI18n(Request $request, $platform)
    {
        $languageId = $request->input('lang');
        if (!$languageId && Auth::user()) {
            $languageId = Auth::user()->language_id;
        }

        if ($languageId) {
            $translations = Translation::select('key', DB::raw('IFNULL(localizations.value, translations.value) as value'))
                ->leftJoin('localizations', function ($join) use ($languageId) {
                    $join->on('localizations.translation_id', '=', 'translations.id');
                    $join->where('localizations.language_id', '=', $languageId);
                })
                ->where('platform', $platform)
                ->get();
        } else {
            $translations = Translation::where('platform', $platform)->get();
        }

        return TranslationResource::collection($translations);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param int $id
     *
     * @return array
     */
    public function update(Request $request, $id)
    {
        $data = $request->all();
        $authUser = Auth::user();

        if ($authUser->type !== User::ADMIN_GROUP_SUPER_ADMIN) {
            $authLanguageCodes = $authUser->translatorLanguages
                ->pluck('code')
                ->toArray();
            $invalidLangs = array_diff(array_keys($data), $authLanguageCodes);

            if (!empty($invalidLangs)) {
                abort(422, 'restricted.languages');
            }
        }

        try {
            // Update default language.
            if (array_key_exists(self::DEFAULT_LANG_CODE, $data)) {
                $translation = Translation::findOrFail($id);
                $translation->fill([
                    'value' => $data[self::DEFAULT_LANG_CODE] ?: ''
                ])->save();
            }

            // Update other language(s).
            $languages = Language::where('code', '!=', self::DEFAULT_LANG_CODE)->get()->toArray();
            foreach ($languages as $language) {
                if (array_key_exists($language['code'], $data)) {
                    $translationValue = $data[$language['code']] ?: '';
                    $localization = Localization::where('translation_id', $id)->where('language_id', $language['id'])->first();
                    if ($localization) {
                        $localization->fill([
                            'value' => $translationValue,
                            'auto_translated' => false,
                        ])->save();
                    } else {
                        Localization::create([
                            'translation_id' => $id,
                            'language_id' => $language['id'],
                            'value' => $translationValue,
                            'auto_translated' => false,
                        ]);
                    }
                }
            }
        } catch (\Exception $e) {
            return ['success' => false, 'message' => 'error_message.localization_update', 'error_message' => $e->getMessage()];
        }

        return ['success' => true, 'message' => 'success_message.localization_update'];
    }

    /**
     * @param string $searchValue
     * @param array $languages
     * @param string $filterPlatform
     *
     * @return array
     */
    private function getIdsFromSearchValues(string $searchValue, array $languages, string $filterPlatform)
    {
        $searchTerm = '%' . $searchValue . '%';
        if ($languages) {
            $sql = "
                SELECT id FROM translations WHERE (value LIKE ? OR `key` LIKE ?) AND platform = ?
                UNION DISTINCT
                SELECT L.translation_id AS id FROM localizations L LEFT JOIN translations T ON L.translation_id = T.id WHERE L.value LIKE ? AND T.platform = ?
            ";
            $queryBindings = [$searchTerm, $searchTerm, $filterPlatform, $searchTerm, $filterPlatform];
        } else {
            $sql = "SELECT id FROM translations WHERE (value LIKE ? OR `key` LIKE ?) AND platform = ?";
            $queryBindings = [$searchTerm, $searchTerm, $filterPlatform];
        }

        $filterIds = DB::select($sql, $queryBindings);

        return $this->convertFilterIdsToSingleArray($filterIds);
    }

    /**
     * @param array $filterValues
     * @param array $languages
     * @param string $filterPlatform
     *
     * @return array
     */
    private function getIdsFromFilterValues(array $filterValues, array $languages, string $filterPlatform)
    {
        $filterValueIds = [];
        foreach ($filterValues as $filterValue) {
            $filter = json_decode($filterValue, true);
            $searchTerm = '%' . $filter['value'] . '%';
            if ($filter['columnName'] === self::TRANSLATION_KEY) {
                $sql = "SELECT id FROM translations WHERE `key` LIKE ? AND platform = ?";
                $queryBindings = [$searchTerm, $filterPlatform];
            } elseif ($filter['columnName'] === self::DEFAULT_LANG_CODE) {
                $sql = "SELECT id FROM translations WHERE value LIKE ? AND platform = ?";
                $queryBindings = [$searchTerm, $filterPlatform];
            } else {
                $index = array_search($filter['columnName'], array_column($languages, 'code'));
                $language = $languages[$index];
                $sql = "SELECT L.translation_id AS id FROM localizations L INNER JOIN translations T ON L.translation_id = T.id WHERE L.value LIKE ? AND L.language_id = ? AND T.platform = ?";
                $queryBindings = [$searchTerm, $language['id'], $filterPlatform];
            }
            $filterIds = DB::select($sql, $queryBindings);

            $filterIdsArr = $this->convertFilterIdsToSingleArray($filterIds);
            if ($filterValueIds) {
                $filterValueIds = array_intersect($filterValueIds, $filterIdsArr);
            } else {
                $filterValueIds = $filterIdsArr;
            }
        }

        return $filterValueIds;
    }

    /**
     * @param array $result
     *
     * @return array
     */
    private function convertFilterIdsToSingleArray(array $result)
    {
        $resultArr = [];
        foreach ($result as $row) {
            $resultArr[] = $row->id;
        }

        return $resultArr;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection|static[]
     */
    public function getTranslations()
    {
        return Translation::with('localizations')->get();
    }
}
