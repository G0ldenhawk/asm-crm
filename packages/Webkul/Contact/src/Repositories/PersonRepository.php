<?php

namespace Webkul\Contact\Repositories;

use Illuminate\Container\Container;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Attribute\Repositories\AttributeValueRepository;
use Webkul\Contact\Contracts\Person;
use Webkul\Core\Eloquent\Repository;

class PersonRepository extends Repository
{
    /**
     * Searchable fields.
     */
    protected $fieldSearchable = [
        'name',
        'emails',
        'contact_numbers',
        'organization_id',
        'job_title',
        'organization.name',
        'user_id',
        'user.name',
    ];

    /**
     * Create a new repository instance.
     *
     * @return void
     */
    public function __construct(
        protected AttributeRepository $attributeRepository,
        protected AttributeValueRepository $attributeValueRepository,
        protected OrganizationRepository $organizationRepository,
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
        return Person::class;
    }

    /**
     * Create.
     *
     * @return Person
     */
    public function create(array $data)
    {
        if (! array_key_exists('contact_numbers', $data)) return $this->createUnderPhoneLock($data);
        return \App\Services\PhoneIdentityCoordinator::run(fn () => $this->createUnderPhoneLock($data));
    }

    private function createUnderPhoneLock(array $data)
    {
        if (array_key_exists('contact_numbers', $data)) {
            \App\Services\PhoneIdentityCoordinator::assertSafeChange($data['contact_numbers']);
        }
        $data = $this->normalizeRequestedName($data);
        $data = $this->sanitizeRequestedPersonData($data);

        if (! empty($data['organization_name'])) {
            $organization = $this->fetchOrCreateOrganizationByName($data['organization_name']);

            $data['organization_id'] = $organization->id;
        }

        if (isset($data['user_id'])) {
            $data['user_id'] = $data['user_id'] ?: null;
        }

        $person = parent::create($data);

        $this->attributeValueRepository->save(array_merge($data, [
            'entity_id' => $person->id,
        ]));

        return $person;
    }

    /**
     * Update.
     *
     * @return Person
     */
    public function update(array $data, $id, $attributes = [])
    {
        if (! array_key_exists('contact_numbers', $data)) return $this->updateUnderPhoneLock($data, $id, $attributes);
        return \App\Services\PhoneIdentityCoordinator::run(fn () => $this->updateUnderPhoneLock($data, $id, $attributes));
    }

    private function updateUnderPhoneLock(array $data, $id, $attributes = [])
    {
        if (array_key_exists('contact_numbers', $data)) {
            \App\Services\PhoneIdentityCoordinator::assertSafeChange($data['contact_numbers'], (int) $id);
        }
        $existing = $this->findOrFail($id);
        $data = $this->normalizeRequestedName($data, $existing);

        if (array_key_exists('user_id', $data)) {
            $data['user_id'] = $data['user_id'] ?: null;
        }

        if (! empty($data['organization_name'])) {
            $organization = $this->fetchOrCreateOrganizationByName($data['organization_name']);

            $data['organization_id'] = $organization->id;

            unset($data['organization_name']);
        }

        $data = $this->sanitizeRequestedPersonData($data, $existing);

        $person = parent::update($data, $id);

        /**
         * If attributes are provided then only save the provided attributes and return.
         */
        if (! empty($attributes)) {
            $conditions = ['entity_type' => $data['entity_type']];

            if (isset($data['quick_add'])) {
                $conditions['quick_add'] = 1;
            }

            $attributes = $this->attributeRepository->where($conditions)
                ->whereIn('code', array_values(array_intersect($attributes, array_keys($data))))
                ->get();

            $this->attributeValueRepository->save(array_merge($data, [
                'entity_id' => $person->id,
            ]), $attributes);

            return $person;
        }

        // The attribute writer otherwise resets omitted booleans to false on partial saves.
        $conditions = ['entity_type' => $data['entity_type']];
        if (isset($data['quick_add'])) {
            $conditions['quick_add'] = 1;
        }
        $submittedAttributes = $this->attributeRepository->where($conditions)
            ->whereIn('code', array_keys($data))
            ->get();
        $this->attributeValueRepository->save(array_merge($data, [
            'entity_id' => $person->id,
        ]), $submittedAttributes);

        return $person;
    }

    public function delete($id)
    {
        return \App\Services\PhoneIdentityCoordinator::run(fn () => parent::delete($id));
    }

    public function deleteWhere(array $where)
    {
        return \App\Services\PhoneIdentityCoordinator::run(fn () => parent::deleteWhere($where));
    }

    public function insert(array $values)
    {
        $rows = array_is_list($values) ? $values : [$values];
        return \App\Services\PhoneIdentityCoordinator::run(function () use ($rows) {
            foreach ($rows as $row) {
                if (array_key_exists('contact_numbers', $row)) \App\Services\PhoneIdentityCoordinator::assertSafeChange($row['contact_numbers']);
                if (! parent::__call('insert', [[$row]])) throw new \RuntimeException('phone_identity_insert_failed');
            }
            return true;
        });
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        $rows = array_is_list($values) ? $values : [$values];
        return \App\Services\PhoneIdentityCoordinator::run(function () use ($rows, $uniqueBy, $update) {
            $affected=0;
            foreach ($rows as $row) {
                if (array_key_exists('contact_numbers', $row)) {
                    if (! in_array($uniqueBy, ['id', ['id']], true)) throw new \RuntimeException('phone_identity_upsert_key_unsupported');
                    $id=isset($row['id']) && \Illuminate\Support\Facades\DB::table('persons')->where('id',$row['id'])->lockForUpdate()->exists() ? (int)$row['id'] : null;
                    \App\Services\PhoneIdentityCoordinator::assertSafeChange($row['contact_numbers'], $id);
                }
                $affected += parent::__call('upsert', [[$row], $uniqueBy, $update]);
            }
            return $affected;
        });
    }

    /**
     * Retrieves customers count based on date.
     *
     * @return int
     */
    public function getCustomerCount($startDate, $endDate)
    {
        return $this
            ->whereBetween('created_at', [$startDate, $endDate])
            ->get()
            ->count();
    }

    /**
     * Fetch or create an organization.
     */
    public function fetchOrCreateOrganizationByName(string $organizationName)
    {
        $organization = $this->organizationRepository->findOneWhere([
            'name' => $organizationName,
        ]);

        return $organization ?: $this->organizationRepository->create([
            'entity_type' => 'organizations',
            'name' => $organizationName,
        ]);
    }

    /**
     * Sanitize requested person data and return the clean array.
     */
    private function normalizeRequestedName(array $data, $existing = null): array
    {
        if (! array_key_exists('first_name', $data) && ! array_key_exists('last_name', $data)) {
            return $data;
        }

        $parts = preg_split('/\s+/u', trim((string) ($existing?->name ?? $data['name'] ?? '')), 2);
        $defaults = ['first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? ''];

        if ($existing) {
            $definitions = $this->attributeRepository->where('entity_type', 'persons')
                ->whereIn('code', array_keys($defaults))->get()->keyBy('code');
            foreach ($defaults as $code => $fallback) {
                $attribute = $definitions->get($code);
                $stored = $attribute ? $existing->attribute_values->firstWhere('attribute_id', $attribute->id) : null;
                // An existing NULL/empty EAV row is an intentional clear, not a missing legacy part.
                if ($stored !== null) {
                    $defaults[$code] = (string) ($stored->text_value ?? '');
                }
            }
        }

        $first = array_key_exists('first_name', $data) ? trim((string) $data['first_name']) : $defaults['first_name'];
        $last = array_key_exists('last_name', $data) ? trim((string) $data['last_name']) : $defaults['last_name'];
        $name = trim($first.' '.$last);

        if ($name === '') {
            throw \Illuminate\Validation\ValidationException::withMessages(['first_name' => 'Укажите имя или фамилию.']);
        }

        $data['name'] = $name;

        return $data;
    }

    private function sanitizeRequestedPersonData(array $data, $existing = null): array
    {
        if (array_key_exists('organization_id', $data) && empty($data['organization_id'])) {
            $data['organization_id'] = null;
        }

        if (array_key_exists('contact_numbers', $data) && is_array($data['contact_numbers'])) {
            $data['contact_numbers'] = array_values(array_filter($data['contact_numbers'],
                fn ($number) => isset($number['value']) && $number['value'] !== ''
            ));
        }

        $identityKeys = ['user_id', 'organization_id', 'emails', 'contact_numbers'];
        $identityChanged = ! $existing || count(array_intersect($identityKeys, array_keys($data))) > 0;

        if ($identityChanged) {
            $user = array_key_exists('user_id', $data) ? $data['user_id'] : $existing?->user_id;
            $organization = array_key_exists('organization_id', $data) ? $data['organization_id'] : $existing?->organization_id;
            $emails = array_key_exists('emails', $data) ? $data['emails'] : $existing?->emails;
            $numbers = array_key_exists('contact_numbers', $data) ? $data['contact_numbers'] : $existing?->contact_numbers;
            $parts = array_filter([$user, $organization, $emails[0]['value'] ?? null]);
            $data['unique_id'] = implode('|', $parts);
            if (! empty($numbers[0]['value'])) {
                $data['unique_id'] .= '|'.$numbers[0]['value'];
            }
        }

        return $data;
    }
}
