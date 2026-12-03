<?php

namespace Dashed\DashedForms\Models;

use Spatie\Activitylog\LogOptions;
use Illuminate\Database\Eloquent\Model;
use Spatie\Translatable\HasTranslations;
use Spatie\Activitylog\Traits\LogsActivity;
use Dashed\DashedForms\Classes\FormVariables;
use Illuminate\Database\Eloquent\SoftDeletes;
use Dashed\DashedPopups\Models\PopupFollowUpFlow;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Dashed\DashedCore\Models\Concerns\HasCustomBlocks;

class Form extends Model
{
    use HasCustomBlocks;
    use HasTranslations;
    use LogsActivity;
    use SoftDeletes;

    protected static $logFillable = true;

    protected $table = 'dashed__forms';

    /**
     * Minimal fillable: only the columns that Filament-driven admin code
     * needs to mass-assign. Existing call-sites that use `forceFill()` or
     * explicit property assignment keep working unchanged.
     */
    protected $fillable = [
        'enrollment_flow_id',
        'customer_mail_subject',
        'customer_mail_body',
        'customer_mail_include_submission',
        'admin_mail_subject',
        'is_public',
        'slug',
        'public_title',
        'public_intro',
        'public_image',
        'closes_at',
        'max_submissions',
        'closed_message',
    ];

    public function enrollmentFlow(): BelongsTo
    {
        return $this->belongsTo(PopupFollowUpFlow::class, 'enrollment_flow_id');
    }

    protected static function booted()
    {
        // Alleen bij definitief verwijderen: een formulier in de prullenbak
        // moet met zijn velden en inzendingen terug kunnen.
        static::deleting(function ($form) {
            if (! $form->isForceDeleting()) {
                return;
            }

            $form->fields()->delete();
            $form->inputs()->delete();
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults();
    }

    public $translatable = [
        'customer_mail_body',
    ];

    protected $casts = [
        'external_options' => 'array',
        'redirect_after_form' => 'array',
        'notification_form_inputs_emails' => 'array',
        'webhooks' => 'array',
        'apis' => 'array',
        'is_public' => 'boolean',
        'closes_at' => 'datetime',
        'max_submissions' => 'integer',
        'customer_mail_include_submission' => 'boolean',
    ];

    public function fields(): HasMany
    {
        return $this->hasMany(FormField::class)
            ->orderBy('sort');
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(FormInput::class);
    }

    public function emailConfirmationFormField(): BelongsTo
    {
        return $this->belongsTo(FormField::class, 'email_confirmation_form_field_id');
    }

    /**
     * Het per-formulier ingestelde mailonderwerp met ingevulde variabelen, of
     * null als er niets is ingesteld en het standaard onderwerp moet gelden.
     *
     * Variabelen komen uit FormVariables::forInput(): :formName: en
     * :siteName: altijd, plus elke veldwaarde van de inzending onder de
     * geslugde veldnaam (veld "E-mailadres" wordt :e_mailadres:). Onbekende
     * variabelen worden leeg, zie FormVariables::replaceText().
     */
    public function resolveMailSubject(string $type, FormInput $formInput): ?string
    {
        $subject = $type === 'admin' ? $this->admin_mail_subject : $this->customer_mail_subject;

        if (blank($subject)) {
            return null;
        }

        return FormVariables::replaceText($subject, FormVariables::forInput($formInput));
    }

    /**
     * The form's own confirmation mail text as HTML with the submission's
     * variables filled in (values escaped), or null when the shared e-mail
     * template has to be used.
     */
    public function resolveCustomerMailBody(FormInput $formInput, ?string $locale = null): ?string
    {
        $body = $this->getTranslation('customer_mail_body', $locale ?: app()->getLocale());

        if (blank($body)) {
            return null;
        }

        $html = cms()->convertToHtml($body);

        // An emptied editor still stores an empty paragraph.
        if (trim(strip_tags($html, '<img>')) === '') {
            return null;
        }

        return FormVariables::replaceHtml($html, FormVariables::forInput($formInput));
    }

    public function scopePublic($query)
    {
        return $query->where('is_public', true)->whereNotNull('slug');
    }

    /**
     * URL of the standalone public page, or null when the form has no
     * public page.
     */
    public function publicUrl(): ?string
    {
        if (! $this->is_public || blank($this->slug)) {
            return null;
        }

        return route('dashed.frontend.forms.public', ['slug' => $this->slug]);
    }

    public function isPastDeadline(): bool
    {
        return $this->closes_at !== null && $this->closes_at->isPast();
    }

    public function hasReachedMaxSubmissions(): bool
    {
        return $this->max_submissions !== null
            && $this->max_submissions > 0
            && $this->inputs()->count() >= $this->max_submissions;
    }

    /**
     * A closed form no longer accepts submissions, wherever it is shown
     * (public page or a form block on a regular page).
     */
    public function isClosed(): bool
    {
        return $this->isPastDeadline() || $this->hasReachedMaxSubmissions();
    }

    public function scopeSearch($query, ?string $search = null)
    {
        if (request()->get('search') ?: $search) {
            $search = strtolower(request()->get('search') ?: $search);

            return $query->where('name', 'LIKE', '%' . $search . '%');
        }
    }
}
