<?php

namespace Webkul\Lead\Repositories;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Attribute\Repositories\AttributeValueRepository;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Core\Eloquent\Repository;
use Webkul\Lead\Contracts\Lead;

class LeadRepository extends Repository
{
    /**
     * Searchable fields.
     */
    protected $fieldSearchable = [
        'title',
        'lead_value',
        'status',
        'user_id',
        'user.name',
        'person_id',
        'person.name',
        'lead_source_id',
        'lead_type_id',
        'lead_pipeline_id',
        'lead_pipeline_stage_id',
        'created_at',
        'closed_at',
        'expected_close_date',
    ];

    /**
     * Create a new repository instance.
     *
     * @return void
     */
    public function __construct(
        protected StageRepository $stageRepository,
        protected PersonRepository $personRepository,
        protected ProductRepository $productRepository,
        protected AttributeRepository $attributeRepository,
        protected AttributeValueRepository $attributeValueRepository,
        Container $container
    ) {
        parent::__construct($container);
    }

    /**
     * Specify model class name.
     *
     * @return mixed
     */
    public function model()
    {
        return Lead::class;
    }

    /**
     * Get leads query.
     *
     * @param  int  $pipelineId
     * @param  int  $pipelineStageId
     * @param  string  $term
     * @param  string  $createdAtRange
     * @return mixed
     */
    public function getLeadsQuery($pipelineId, $pipelineStageId, $term, $createdAtRange)
    {
        return $this->with([
            'attribute_values',
            'pipeline',
            'stage',
        ])->scopeQuery(function ($query) use ($pipelineId, $pipelineStageId, $term, $createdAtRange) {
            return $query->select(
                'leads.id as id',
                'leads.created_at as created_at',
                'title',
                'lead_value',
                'persons.name as person_name',
                'leads.person_id as person_id',
                'lead_pipelines.id as lead_pipeline_id',
                'lead_pipeline_stages.name as status',
                'lead_pipeline_stages.id as lead_pipeline_stage_id'
            )
                ->addSelect(DB::raw('DATEDIFF('.DB::getTablePrefix().'leads.created_at + INTERVAL lead_pipelines.rotten_days DAY, now()) as rotten_days'))
                ->leftJoin('persons', 'leads.person_id', '=', 'persons.id')
                ->leftJoin('lead_pipelines', 'leads.lead_pipeline_id', '=', 'lead_pipelines.id')
                ->leftJoin('lead_pipeline_stages', 'leads.lead_pipeline_stage_id', '=', 'lead_pipeline_stages.id')
                ->where('title', 'like', "%$term%")
                ->where('leads.lead_pipeline_id', $pipelineId)
                ->where('leads.lead_pipeline_stage_id', $pipelineStageId)
                ->when($createdAtRange, function ($query) use ($createdAtRange) {
                    return $query->whereBetween('leads.created_at', $createdAtRange);
                })
                ->where(function ($query) {
                    if (auth()->guard('user')->check() && auth()->guard('user')->user()->view_permission !== 'global') {
                        $userIds = bouncer()->getAuthorizedUserIds() ?? [];
                        $query->whereIn('leads.user_id', $userIds);
                    }
                });
        });
    }

    /**
     * Create.
     *
     * @return Lead
     */
    public function create(array $data)
    {
        if (empty($data['person']) || ! empty($data['person']['id'])) return $this->createUnderPhoneLock($data);
        return \App\Services\PhoneIdentityCoordinator::run(fn () => $this->createUnderPhoneLock($data));
    }

    private function createUnderPhoneLock(array $data)
    {
        /**
         * If a person is provided, create or update the person and set the `person_id`.
         */
        if (isset($data['person'])) {
            if (! empty($data['person']['id'])) {
                $person = $this->personRepository->findOrFail($data['person']['id']);
            } else {
                /**
                 * Assign the person to the lead owner (falling back to the current user) so that the
                 * person is not created with a null `user_id`, which would otherwise hide it from the
                 * person listing for users restricted to group/individual data scope.
                 */
                $person = $this->personRepository->create(array_merge($data['person'], [
                    'entity_type' => 'persons',
                    'user_id' => $data['user_id'] ?? auth()->guard('user')->id(),
                ]));
            }

            $data['person_id'] = $person->id;
        }

        if (empty($data['expected_close_date'])) {
            $data['expected_close_date'] = null;
        }

        $pipelineRepository = app(PipelineRepository::class);

        if (empty($data['lead_pipeline_id'])) {
            if (! empty($data['lead_pipeline_stage_id'])) {
                $stage = $this->stageRepository->find($data['lead_pipeline_stage_id']);

                $data['lead_pipeline_id'] = $stage?->lead_pipeline_id;
            }

            if (empty($data['lead_pipeline_id'])) {
                $data['lead_pipeline_id'] = $pipelineRepository->getDefaultPipeline()?->id;
            }
        }

        if (empty($data['lead_pipeline_stage_id'])) {
            $pipeline = $pipelineRepository->find($data['lead_pipeline_id'] ?? 0);

            $data['lead_pipeline_stage_id'] = $pipeline?->stages()->first()?->id;
        }

        // Keep the EAV payload aligned with the approved native INSERT owner rule.
        if ((int) ($data['lead_pipeline_id'] ?? 0) === 2) $data['user_id'] = 11;
        elseif ((int) ($data['lead_pipeline_id'] ?? 0) === 4) $data['user_id'] = 341;

        $lead = parent::create(array_merge([
            'lead_pipeline_id' => 1,
            'lead_pipeline_stage_id' => 1,
        ], $data));

        $this->attributeValueRepository->save(array_merge($data, [
            'entity_id' => $lead->id,
        ]));

        if (isset($data['products'])) {
            foreach ($data['products'] as $product) {
                $this->productRepository->create(array_merge($product, [
                    'lead_id' => $lead->id,
                    'amount' => $product['price'] * $product['quantity'],
                ]));
            }
        }

        return $lead;
    }

    /**
     * Update.
     *
     * @param  int  $id
     * @param  array|Collection  $attributes
     * @return Lead
     */
    public function update(array $data, $id, $attributes = [])
    {
        if (empty($data['person']) || ! empty($data['person']['id'])) return $this->updateUnderPhoneLock($data, $id, $attributes);
        return \App\Services\PhoneIdentityCoordinator::run(fn () => $this->updateUnderPhoneLock($data, $id, $attributes));
    }

    private function updateUnderPhoneLock(array $data, $id, $attributes = [])
    {
        /**
         * If a person is provided, create or update the person and set the `person_id`.
         * Be cautious, as a lead can be updated without providing person data.
         * For example, in the lead Kanban section, when switching stages, only the stage will be updated.
         */
        if (isset($data['person'])) {
            if (! empty($data['person']['id'])) {
                $person = $this->personRepository->findOrFail($data['person']['id']);
            } else {
                /**
                 * Assign the person to the lead owner (falling back to the current user) so that the
                 * person is not created with a null `user_id`, which would otherwise hide it from the
                 * person listing for users restricted to group/individual data scope.
                 */
                $person = $this->personRepository->create(array_merge($data['person'], [
                    'entity_type' => 'persons',
                    'user_id' => $data['user_id'] ?? auth()->guard('user')->id(),
                ]));
            }

            $data['person_id'] = $person->id;
        }

        if (isset($data['lead_pipeline_stage_id'])) {
            $stage = $this->stageRepository->find($data['lead_pipeline_stage_id']);

            if (in_array($stage->code, ['won', 'lost'])) {
                $data['closed_at'] = $data['closed_at'] ?? Carbon::now();
            } else {
                $data['closed_at'] = null;
            }
        }

        if (array_key_exists('expected_close_date', $data) && empty($data['expected_close_date'])) {
            $data['expected_close_date'] = null;
        }

        $forceOwnerAttribute = false;
        // Override only an actual pipeline change; same-pipeline manual edits remain possible.
        if (array_key_exists('lead_pipeline_id', $data)) {
            $priorPipeline = (int) $this->findOrFail($id)->lead_pipeline_id;
            $nextPipeline = (int) $data['lead_pipeline_id'];
            if ($priorPipeline !== $nextPipeline) {
                if ($nextPipeline === 2) { $data['user_id'] = 11; $forceOwnerAttribute = true; }
                elseif ($nextPipeline === 4) { $data['user_id'] = 341; $forceOwnerAttribute = true; }
            }
        }

        $lead = parent::update($data, $id);

        /**
         * If attributes are provided, only save the provided attributes and return.
         * A collection of attributes may also be provided, which will be treated as valid,
         * regardless of whether it is empty or not.
         */
        if (! empty($attributes)) {
            /**
             * If attributes are provided as an array, then fetch the attributes from the database;
             * otherwise, use the provided collection of attributes.
             */
            if (is_array($attributes)) {
                $conditions = ['entity_type' => $data['entity_type']];

                if (isset($data['quick_add'])) {
                    $conditions['quick_add'] = 1;
                }

                $attributes = $this->attributeRepository->where($conditions)
                    ->whereIn('code', $attributes)
                    ->get();
            }

            if ($forceOwnerAttribute && ! $attributes->contains('code', 'user_id')) {
                $ownerAttribute = $this->attributeRepository->where(['entity_type' => 'leads', 'code' => 'user_id'])->first();
                if (! $ownerAttribute) throw new \RuntimeException('lead_owner_attribute_missing');
                $attributes->push($ownerAttribute);
            }

            $this->attributeValueRepository->save(array_merge($data, [
                'entity_id' => $lead->id,
            ]), $attributes);

            return $lead;
        }

        $this->attributeValueRepository->save(array_merge($data, [
            'entity_id' => $lead->id,
        ]));

        $previousProductIds = $lead->products()->pluck('id');

        if (isset($data['products'])) {
            foreach ($data['products'] as $productId => $productInputs) {
                if (Str::contains($productId, 'product_')) {
                    $this->productRepository->create(array_merge([
                        'lead_id' => $lead->id,
                    ], $productInputs));
                } else {
                    if (is_numeric($index = $previousProductIds->search($productId))) {
                        $previousProductIds->forget($index);
                    }

                    $this->productRepository->update($productInputs, $productId);
                }
            }
        }

        foreach ($previousProductIds as $productId) {
            $this->productRepository->delete($productId);
        }

        return $lead;
    }
}
