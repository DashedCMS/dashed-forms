<?php

namespace Dashed\DashedForms\Livewire;

use Livewire\Component;
use Livewire\WithFileUploads;
use Illuminate\Support\Facades\App;
use Dashed\DashedCore\Classes\Sites;
use Illuminate\Support\Facades\Mail;
use Dashed\DashedForms\Models\FormField;
use Dashed\DashedForms\Models\FormInput;
use Filament\Notifications\Notification;
use Dashed\DashedCore\Classes\RateLimits;
use Dashed\DashedCore\Classes\EmailCapture;
use Dashed\DashedCore\Models\Customsetting;
use Illuminate\Support\Facades\RateLimiter;
use Dashed\DashedForms\Events\FormSubmitted;
use Dashed\DashedForms\Enums\MailingProviders;
use Dashed\DashedForms\Jobs\SyncFormInputApisJob;
use Dashed\DashedTranslations\Models\Translation;
use Dashed\DashedCore\Notifications\AdminNotifier;
use Dashed\DashedForms\Validations\ValidatesMcaptcha;
use Dashed\DashedForms\Validations\ValidatesRecaptcha;
use Dashed\DashedForms\Mail\CustomFormSubmitConfirmationMail;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Dashed\DashedForms\Mail\AdminCustomFormSubmitConfirmationMail;

class Form extends Component
{
    use WithFileUploads;

    /** Naam van de limiter in RateLimits, ingesteld bij Instellingen, Beveiliging. */
    public const SUBMIT_LIMITER = 'dashed-form-submit';

    /** Standaard inzendingen per IP-adres per minuut, ook de terugval zonder RateLimits. */
    public const SUBMIT_PER_MINUTE = 5;

    /**
     * Bevestigingsmails per IP-adres per uur. Vast, los van de instelbare
     * inzendlimiet: die kan op 0 (uit) staan, en het mailadres komt van de
     * bezoeker, dus zonder deze grens is het formulier een gratis verzendserver.
     */
    public const CONFIRMATION_MAILS_PER_HOUR = 10;

    public \Dashed\DashedForms\Models\Form $form;

    public array $values = [];

    public array $blockData = [];

    public array $inputData = [];

    public bool $formSent = false;

    public bool $singleColumn = false;

    public ?string $buttonTitle = '';

    public string $gRecaptchaResponse = ''; // wordt door de package gebruikt

    public string $mcaptchaToken = ''; // gevuld door mCaptcha vanilla-glue script

    protected $listeners = [
        'setValue',
    ];

    /**
     * Uploadpoort van dashed-core (Security\Uploads\UploadGate): bezoekers
     * mogen alleen uploaden naar `values.{fieldName}` van een bestandsveld van
     * dit formulier (type "file", of "input" met input_type "file").
     */
    public function acceptsGuestUpload(string $property): bool
    {
        if (! str_starts_with($property, 'values.')) {
            return false;
        }

        $fieldName = substr($property, strlen('values.'));

        return $this->form->fields->contains(
            fn ($field) => $field->fieldName === $fieldName
                && ($field->type === 'file' || ($field->type === 'input' && $field->input_type === 'file'))
        );
    }

    public function mount(\Dashed\DashedForms\Models\Form $formId, array $blockData = [], array $inputData = [], bool $singleColumn = false, ?string $buttonTitle = '')
    {
        if (Customsetting::get('google_recaptcha_site_key')) {
            config([
                'services.google.recaptcha.site_key' => Customsetting::get('google_recaptcha_site_key'),
                'services.google.recaptcha.secret_key' => Customsetting::get('google_recaptcha_secret_key'),
            ]);
        }

        if (Customsetting::get('mcaptcha_site_key')) {
            config([
                'services.mcaptcha.instance_url' => Customsetting::get('mcaptcha_instance_url'),
                'services.mcaptcha.site_key' => Customsetting::get('mcaptcha_site_key'),
                'services.mcaptcha.secret' => Customsetting::get('mcaptcha_secret'),
            ]);
        }

        $this->singleColumn = $singleColumn;
        $this->form = $formId;
        $this->blockData = $blockData;
        $this->inputData = $inputData;
        $this->buttonTitle = $buttonTitle;
        $this->resetForm();
    }

    public function getFormFieldsProperty()
    {
        return $this->form->fields;
    }

    public function resetForm()
    {
        foreach ($this->formFields as $field) {
            match ($field->type) {
                'radio' => $field->required ? $this->values[$field->fieldName] = ($field->options[0]['name'] ?? []) : [],
                'select' => $this->values[$field->fieldName] = ($field->options[0]['name'] ?? null),
                'select-image' => $this->values[$field->fieldName] = ($field->options[0]['image'] ?? null),
                'input' => $this->values[$field->fieldName] = request()->get(str($field->name)->slug(), $this->inputData[(string) str($field->name)->slug()] ?? ''),
                'textarea' => $this->values[$field->fieldName] = request()->get(str($field->name)->slug(), $this->inputData[(string) str($field->name)->slug()] ?? ''),
                'file' => $this->values[$field->fieldName] = '',
                default => null,
            };
        }
    }

    protected function mapRules(FormField $field): array
    {
        $rules = [
            'nullable',
        ];

        if ($field->required) {
            $rules[] = 'required';
        }

        if ($field->type === 'input') {
            $rules[] = 'max:255';
            $rules[] = 'string';

            if ($field->regex) {
                $rules[] = 'regex:'.$field->regex;
            }
        }

        if ($field->type === 'textarea') {
            $rules[] = 'max:5000';
            $rules[] = 'string';
        }

        if ($field->type === 'file') {
            $rules[] = 'file';
            $rules[] = 'max:10240';
            $rules[] = 'mimes:pdf,jpg,jpeg,png,doc,docx,xls,xlsx';
        }

        return $rules;
    }

    protected function validationAttributes()
    {
        return collect($this->formFields)
            ->flatMap(fn (FormField $field) => ['values.'.$field->fieldName => strtolower($field->name)])
            ->toArray();
    }

    public function rules()
    {
        return collect($this->formFields)
            ->flatMap(fn (FormField $field) => ['values.'.$field->fieldName => $this->mapRules($field)])
            ->toArray();
    }

    public function setValue($field, $value)
    {
        $this->values[$field] = $value;
    }

    #[ValidatesRecaptcha]
    #[ValidatesMcaptcha]
    public function submit()
    {
        // Server-side guard: a deadline or the maximum can pass while the
        // visitor has the form open.
        if ($this->form->isClosed()) {
            return;
        }

        // Telt ook zonder captcha, en vóór de validatie, zodat ook een reeks
        // ongeldige pogingen begrensd is.
        $retryAfter = $this->hitSubmitLimit();
        if ($retryAfter !== null) {
            $this->addError('values', Translation::get('form-too-many-submissions', 'form', 'Je hebt dit formulier te vaak verstuurd. Probeer het over :seconds: seconden opnieuw.', 'text', [
                'seconds' => $retryAfter,
            ]));

            return;
        }

        $this->validate();

        // 2. Rest van je oorspronkelijke flow
        $formValues = [];

        $formInput = new FormInput();
        $formInput->form_id = $this->form->id;
        $formInput->ip = request()->ip();
        $formInput->user_agent = request()->userAgent();
        $formInput->from_url = url()->previous();
        $formInput->site_id = Sites::getActive();
        $formInput->locale = App::getLocale();
        $formInput->save();

        // Alleen velden van dit formulier, op de exacte veldnaam: de validatie
        // hierboven loopt over precies die sleutels. Een andere sleutel (een veld
        // van een ander formulier, of een eigen naam met hetzelfde id erachter)
        // zou anders ongevalideerd opgeslagen worden.
        $fieldsByName = $this->formFields->keyBy(fn (FormField $field) => $field->fieldName);

        foreach ($this->values as $fieldName => $value) {
            $field = $fieldsByName->get((string) $fieldName);
            if (! $field) {
                continue;
            }

            if ($field->type == 'checkbox' && is_array($value)) {
                $value = array_keys($value);
                $value = str(implode(', ', $value))->headline();
            }

            if ($value !== null && $value !== '') {
                $formInput->formFields()->create([
                    'value' => $value,
                    'form_field_id' => $field->id,
                ]);

                if ($formInput->form->emailConfirmationFormField && $field->id == $formInput->form->emailConfirmationFormField->id) {
                    $sendToFieldValue = $value;
                }

                // Elke email-veldwaarde meteen in de globale captura
                // stoppen — dit dekt alle losse formulieren (contact,
                // nieuwsbrief, custom) zonder per form expliciete hooks.
                // dashed-forms gebruikt `type=input` met `input_type=email`
                // voor e-mail-velden; daarnaast valideren we de waarde zelf
                // zodat ook generieke text-velden met geldige adressen
                // worden meegepakt.
                if (is_string($value) && (
                    (($field->type ?? null) === 'input' && ($field->input_type ?? null) === 'email')
                    || filter_var(trim($value), FILTER_VALIDATE_EMAIL)
                )) {
                    EmailCapture::capture($value, 'form:'.($formInput->form->name ?? 'unknown'));
                }

                $formValues[$field->name] = $field->type == 'file'
                    ? \Dashed\DashedCore\Security\Uploads\PrivateUploads::urlFor($value)
                    : $value;
            }
        }

        // FormSubmitted event lets downstream marketing listeners (newsletter
        // enrolment, lead-flow signup, etc.) react without coupling form-input
        // persistence to specific consumers.
        $submitted = new FormSubmitted(
            form_id: (int) $formInput->form_id,
            form_input_id: (int) $formInput->id,
            email: $sendToFieldValue ?? null,
            locale: $formInput->locale ?: app()->getLocale(),
            site_id: $formInput->site_id,
        );
        event($submitted);

        if ($formInput->should_send_api && (int) $formInput->api_send !== 1) {
            SyncFormInputApisJob::dispatch($formInput->id);
        }

        if (($sendToFieldValue ?? false) && $this->mayMailConfirmation()) {
            try {
                Mail::to($sendToFieldValue)->send(new CustomFormSubmitConfirmationMail($formInput));
            } catch (\Exception $e) {
            }
        }

        try {
            $adminMailable = new AdminCustomFormSubmitConfirmationMail($formInput, $sendToFieldValue ?? null);

            // Telegram één keer versturen, los van het aantal email-recipients,
            // zodat het channel werkt zelfs als notification_form_inputs_emails
            // leeg is, en niet N keer afgaat bij meerdere mail-recipients.
            AdminNotifier::send($adminMailable, null, ['telegram']);

            $notificationFormInputsEmails = $this->form->notification_form_inputs_emails ?: Customsetting::get('notification_form_inputs_emails', Sites::getActive(), []);
            if (count($notificationFormInputsEmails)) {
                foreach ($notificationFormInputsEmails as $notificationFormInputsEmail) {
                    AdminNotifier::send($adminMailable, $notificationFormInputsEmail, ['mail']);
                }
            }
        } catch (\Exception $e) {
        }

        foreach (MailingProviders::cases() as $provider) {
            $provider = $provider->getClass();
            if ($provider->connected) {
                $provider->createContactFromFormInput($formInput);
            }
        }

        $this->resetForm();
        $this->formSent = true;

        Notification::make()
            ->success()
            ->body(Translation::get('your-form-'.str($this->form->name)->slug().'-has-been-sent', 'form', 'Je bericht is verzonden!'))
            ->send();

        $redirectUrl = $this->form->redirect_after_form ? linkHelper()->getUrl($this->form->redirect_after_form) : '';

        $this->dispatch('formSubmitted', [
            'formId' => $this->form->id,
            'redirectUrl' => $redirectUrl,
            'data' => $formValues,
            'formName' => $this->form->name,
            'metaEventId' => $submitted->meta_event_id,
        ]);

        if ($redirectUrl && Customsetting::get('form_redirect_server_side', null, true)) {
            return redirect($redirectUrl);
        }
    }

    /**
     * Geeft het aantal seconden tot de volgende poging, of null als de inzending
     * door mag (en telt hem dan mee).
     */
    protected function hitSubmitLimit(): ?int
    {
        $ip = request()->ip() ?: 'unknown';

        if (method_exists(RateLimits::class, 'extend') && array_key_exists(self::SUBMIT_LIMITER, RateLimits::all())) {
            return RateLimits::hit(self::SUBMIT_LIMITER, $ip);
        }

        // Oudere dashed-core zonder eigen limiters: vaste grens.
        $key = self::SUBMIT_LIMITER . '|' . $ip;
        if (RateLimiter::tooManyAttempts($key, self::SUBMIT_PER_MINUTE)) {
            return RateLimiter::availableIn($key);
        }
        RateLimiter::hit($key, 60);

        return null;
    }

    protected function mayMailConfirmation(): bool
    {
        $key = 'dashed-form-confirmation-mail|' . (request()->ip() ?: 'unknown');

        if (RateLimiter::tooManyAttempts($key, self::CONFIRMATION_MAILS_PER_HOUR)) {
            return false;
        }

        RateLimiter::hit($key, 3600);

        return true;
    }

    /**
     * Bots sturen soms een Livewire-payload met een array voor een scalar property
     * (mcaptchaToken, formSent, ...). PHP gooit dan een TypeError (500, ruis in de
     * foutenlogs). Weiger zo'n update netjes met een 422.
     */
    public function updating($name, $value)
    {
        if (is_array($value) && in_array($name, ['formSent', 'singleColumn', 'buttonTitle', 'gRecaptchaResponse', 'mcaptchaToken'], true)) {
            abort(422);
        }
    }

    public function updated($name, $value)
    {
        if ($value instanceof TemporaryUploadedFile) {
            // Rate limiting tegen ongeauthenticeerde upload-/opslag-misbruik (DoS).
            $uploadKey = 'form-upload:' . request()->ip();
            if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($uploadKey, 20)) {
                $this->values[str($name)->explode('.')->last()] = null;
                $this->addError($name, 'Te veel uploads, probeer het later opnieuw.');

                return;
            }
            \Illuminate\Support\Facades\RateLimiter::hit($uploadKey, 60);

            $allowedExtensions = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'stl', 'obj', '3mf'];
            // Leid de extensie af van de inhoud (guessExtension), niet van de client-naam.
            // STL, OBJ en 3MF herkent finfo niet (bin, txt, zip): PrivateUploads::extensionFor kent die op naam.
            $extension = \Dashed\DashedCore\Security\Uploads\PrivateUploads::extensionFor($value)
                ?: strtolower((string) ($value->guessExtension() ?: $value->getClientOriginalExtension()));

            // Het bestand wordt hier al permanent opgeslagen (vóór submit-validatie), dus
            // controleer extensie en grootte meteen en weiger ongeldige uploads.
            if (! in_array($extension, $allowedExtensions, true) || $value->getSize() > 10 * 1024 * 1024) {
                $this->values[str($name)->explode('.')->last()] = null;
                $this->addError($name, 'Ongeldig of te groot bestand.');

                return;
            }

            // Privé, onder een gegenereerde naam (dashed-core PrivateUploads). Ophalen
            // alleen via de beveiligde route; nooit meer publiek in dashed/forms.
            $path = \Dashed\DashedCore\Security\Uploads\PrivateUploads::store($value, 'forms', $allowedExtensions);
            $value->delete();

            if (! $path) {
                $this->values[str($name)->explode('.')->last()] = null;
                $this->addError($name, 'Ongeldig of te groot bestand.');

                return;
            }

            $this->values[str($name)->explode('.')->last()] = $path;
        }
    }

    public function setValueForField(string $field, string $value)
    {
        $this->values[$field] = $value;
    }

    public function getClosedMessageProperty(): string
    {
        return $this->form->closed_message
            ?: Translation::get('form-closed', 'forms', 'De inschrijving voor dit formulier is gesloten.');
    }

    public function render()
    {
        // Keep the success message visible for whoever filled the last spot.
        if (! $this->formSent && $this->form->isClosed()) {
            $closedView = config('dashed-core.site_theme', 'dashed').'.forms.form-closed';

            return view(view()->exists($closedView) ? $closedView : 'dashed-forms::frontend.form-closed');
        }

        if (view()->exists('dashed.forms.'.str($this->form->name)->slug().'-form')) {
            return view(config('dashed-core.site_theme', 'dashed').'.forms.'.str($this->form->name)->slug().'-form');
        }

        return view(config('dashed-core.site_theme', 'dashed').'.forms.form');
    }
}
