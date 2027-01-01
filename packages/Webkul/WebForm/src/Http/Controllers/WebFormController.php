<?php

namespace Webkul\WebForm\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Event;
use Illuminate\View\View;
use Webkul\Attribute\Repositories\AttributeRepository;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\TypeRepository;
use Webkul\WebForm\Http\Requests\WebForm;
use Webkul\WebForm\Repositories\WebFormRepository;

class WebFormController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected AttributeRepository $attributeRepository,
        protected WebFormRepository $webFormRepository,
        protected PersonRepository $personRepository,
        protected LeadRepository $leadRepository,
        protected PipelineRepository $pipelineRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
    ) {}

    /**
     * Remove the specified email template from storage.
     */
    public function formJS(string $formId): Response
    {
        $webForm = $this->webFormRepository->findOneByField('form_id', $formId);

        return response()->view('web_form::settings.web-forms.embed', compact('webForm'))
            ->header('Content-Type', 'text/javascript');
    }

    /**
     * Remove the specified email template from storage.
     */
    public function formStore(int $id): JsonResponse
    {
        $afterEvents=[];
        $response=\App\Services\PhoneIdentityCoordinator::run(function () use ($id, &$afterEvents) {
            $afterEvents=[];
            return $this->formStoreUnderPhoneLock($id, $afterEvents);
        });
        foreach ($afterEvents as [$name, $entity]) Event::dispatch($name, $entity);
        return $response;
    }

    private function formStoreUnderPhoneLock(int $id, array &$afterEvents): JsonResponse
    {
        $webForm = $this->webFormRepository->findOrFail($id);

        // Public submissions may contain only visible fields configured for this form.
        // System ownership, identity, pipeline and linkage fields are never caller-controlled.
        $forbidden = ['id', 'user_id', 'unique_id', 'organization_id', 'person_id',
            'lead_pipeline_id', 'lead_pipeline_stage_id', 'status', 'closed_at'];
        $allowed = ['persons' => [], 'leads' => []];
        $required = [];
        foreach ($webForm->attributes()->with('attribute')->get() as $configured) {
            $attribute = $configured->attribute;
            if (! $attribute || $configured->is_hidden || ! array_key_exists($attribute->entity_type, $allowed)
                || in_array($attribute->code, $forbidden, true)) {
                continue;
            }
            $allowed[$attribute->entity_type][] = $attribute->code;
            if ($configured->is_required) {
                $key = $attribute->entity_type.'.'.$attribute->code;
                $required[$key] = in_array($attribute->type, ['email', 'phone'], true)
                    ? ['required', 'array', 'min:1'] : ['required'];
                if (in_array($attribute->type, ['email', 'phone'], true)) {
                    $required[$key.'.0.value'] = ['required'];
                }
            }
        }
        $data = [];
        foreach (['persons', 'leads'] as $entity) {
            $submitted = request($entity, []);
            if (! is_array($submitted)) {
                return response()->json(['message' => 'Недопустимые поля формы.'], 422);
            }
            $unexpected = array_diff(array_keys($submitted), $allowed[$entity]);
            if (count($unexpected) > 0) {
                return response()->json(['message' => 'Недопустимые поля формы.'], 422);
            }
            $data[$entity] = array_intersect_key($submitted, array_flip($allowed[$entity]));
        }
        validator($data, $required)->validate();
        request()->merge($data);

        // Compare complete normalized values, not substrings. Inspect all submitted and
        // stored channels: public input is not evidence of ownership of any match.
        $emails = collect(request('persons.emails', []))->pluck('value')
            ->map(fn ($value) => mb_strtolower(trim((string) $value)))
            ->filter()->unique()->all();
        $normalizePhone = static function ($value) {
            $raw=trim((string) $value);
            if ($raw === '') return '';
            return \App\Services\PhoneIdentityCoordinator::canonical($raw) ?? 'raw:'.$raw;
        };
        $phones = collect(request('persons.contact_numbers', []))->pluck('value')
            ->map($normalizePhone)->filter()->unique()->all();
        $person = null;
        if ($emails || $phones) {
            $this->personRepository->getModel()->select(['id', 'emails', 'contact_numbers'])
                ->chunkById(500, function ($people) use ($emails, $phones, $normalizePhone, &$person) {
                    foreach ($people as $candidate) {
                        foreach ($candidate->emails ?? [] as $entry) {
                            if (in_array(mb_strtolower(trim((string) ($entry['value'] ?? ''))), $emails, true)) {
                                $person = $candidate;
                                return false;
                            }
                        }
                        foreach ($candidate->contact_numbers ?? [] as $entry) {
                            $number = $normalizePhone($entry['value'] ?? '');
                            if ($number !== '' && in_array($number, $phones, true)) {
                                $person = $candidate;
                                return false;
                            }
                        }
                    }
                });
        }

        // A supplied email or phone is not proof of contact ownership. Never overwrite or silently
        // discard submitted details for a matched existing contact via this public endpoint.
        if ($person) {
            return response()->json(['message' => 'Заявка требует ручной обработки. Свяжитесь с нами.'], 409);
        }

        app(WebForm::class);

        if ($webForm->create_lead) {
            request()->request->add(['entity_type' => 'leads']);

            Event::dispatch('lead.create.before');

            $data = request('leads');

            $data['entity_type'] = 'leads';

            $data['person'] = request('persons');

            $data['status'] = 1;

            /**
             * The pipeline is configured on the web form by the admin, so the default pipeline is
             * only used when the web form does not point to one.
             */
            $pipeline = $webForm->lead_pipeline_id
                ? $this->pipelineRepository->find($webForm->lead_pipeline_id)
                : null;

            if (! $pipeline) {
                $pipeline = $this->pipelineRepository->getDefaultPipeline();
            }

            $stage = $pipeline->stages()->first();

            $data['lead_pipeline_id'] = $pipeline->id;

            $data['lead_pipeline_stage_id'] = $stage->id;

            $data['title'] = request('leads.title') ?: 'Заявка с веб-формы';

            $data['lead_value'] = request('leads.lead_value') ?: 0;

            if (! request('leads.lead_source_id')) {
                $source = $this->sourceRepository->findOneByField('name', 'Web Form');

                if (! $source) {
                    $source = $this->sourceRepository->first();
                }

                $data['lead_source_id'] = $source->id;
            }

            $data['lead_type_id'] = request('leads.lead_type_id') ?: $this->typeRepository->first()->id;

            $lead = $this->leadRepository->create($data);

            $afterEvents[] = ['lead.create.after', $lead];
        } else {
            if (! $person) {
                Event::dispatch('contacts.person.create.before');

                $data = request('persons');

                request()->request->add(['entity_type' => 'persons']);

                $data['entity_type'] = 'persons';

                $person = $this->personRepository->create($data);

                $afterEvents[] = ['contacts.person.create.after', $person];
            }
        }

        if ($webForm->submit_success_action == 'message') {
            return response()->json([
                'message' => $webForm->submit_success_content,
            ], 200);
        } else {
            return response()->json([
                'redirect' => $webForm->submit_success_content,
            ], 301);
        }
    }

    /**
     * Remove the specified email template from storage.
     */
    public function preview(string $id): View
    {
        $webForm = $this->webFormRepository->findOneByField('form_id', $id);

        if (is_null($webForm)) {
            abort(404);
        }

        return view('web_form::settings.web-forms.preview', compact('webForm'));
    }

    /**
     * Preview the web form from datagrid.
     */
    public function view(int $id): View
    {
        $webForm = $this->webFormRepository->findOneByField('id', $id);

        request()->merge(['id' => $webForm->form_id]);

        if (is_null($webForm)) {
            abort(404);
        }

        return view('web_form::settings.web-forms.preview', compact('webForm'));
    }
}
