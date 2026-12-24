<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Domain\Enums\GuestConfirmationMode;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Infrastructure\PersonalData\NamedParticipants;

/**
 * @property string $id
 * @property string $tournament_id
 * @property string|null $user_id
 * @property string|null $guest_name
 * @property string|null $guest_email
 * @property string|null $cancellation_token
 * @property ParticipantStatus $status
 * @property int|null $seed
 * @property bool $has_received_bye
 * @property Carbon|null $registered_at
 * @property Carbon|null $checked_in_at
 * @property Carbon|null $email_confirmed_at
 * @property Carbon|null $confirmation_expires_at
 * @property string|null $confirmation_token
 * @property Carbon|null $confirmation_sent_at
 * @property GuestConfirmationMode|null $confirmation_mode
 * @property string|null $fingerprint
 * @property Carbon|null $reminder_sent_at
 * @property Carbon|null $anonymized_at
 * @property bool $counted_elsewhere
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read TournamentModel $tournament
 * @property-read UserModel|null $user
 * @property-read Collection<int, MatchModel> $matchesAsPlayer1
 * @property-read Collection<int, MatchModel> $matchesAsPlayer2
 * @property-read StandingModel|null $standing
 * @property-read string $participant_name
 */
final class ParticipantModel extends Model
{
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    protected $table = 'tournaments_participants';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'tournament_id',
        'user_id',
        'guest_name',
        'guest_email',
        'cancellation_token',
        'status',
        'seed',
        'has_received_bye',
        'registered_at',
        'checked_in_at',
        'email_confirmed_at',
        'confirmation_expires_at',
        'confirmation_token',
        'confirmation_sent_at',
        'confirmation_mode',
        'fingerprint',
        'reminder_sent_at',
        'anonymized_at',
        'counted_elsewhere',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ParticipantStatus::class,
            'seed' => 'integer',
            'has_received_bye' => 'boolean',
            'registered_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'email_confirmed_at' => 'datetime',
            'confirmation_expires_at' => 'datetime',
            'confirmation_sent_at' => 'datetime',
            'confirmation_mode' => GuestConfirmationMode::class,
            'reminder_sent_at' => 'datetime',
            'anonymized_at' => 'datetime',
            'counted_elsewhere' => 'boolean',
        ];
    }

    /**
     * With the notices that name them, or not at all: afterwards nobody could tell whose they were.
     * Under the tournament's lock, as every change of a registration.
     */
    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            TournamentModel::query()->whereKey($this->tournament_id)->lockForUpdate()->value('id');
            $deleted = parent::delete();
            app(NamedParticipants::class)->forget([$this->id]);

            return $deleted;
        });
    }

    /**
     * Guests that still have something to erase: the ones never anonymized and, should anything have
     * written a whole row back, the ones that hold an address, a link or a trace again.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeGuestsToErase(Builder $query): Builder
    {
        return $query->whereNull('user_id')->where(static fn (Builder $kept): Builder => $kept
            ->whereNull('anonymized_at')
            ->orWhereNotNull('guest_email')
            ->orWhereNotNull('cancellation_token')
            ->orWhereNotNull('confirmation_token')
            ->orWhereNotNull('fingerprint'));
    }

    /**
     * Guest registrations an account took over while it had a withdrawn one of its own, from before the
     * claim emptied them: withdrawn, with the address and without the links, which only a claim takes
     * away and leaves the address. What the claim copied to the account's registration tells them for
     * sure: when the confirmation was sent or, with none, when the address counted as confirmed. A date
     * of the account's own registration is no copy, so a guest from before the links is never taken for one.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeClaimedByAnAccount(Builder $query): Builder
    {
        $guest = $this->getTable();

        return $query
            ->whereNull('user_id')
            ->where('status', ParticipantStatus::Withdrawn->value)
            ->whereNull('cancellation_token')
            ->whereNull('confirmation_token')
            ->whereNotNull('guest_email')
            ->whereExists(static fn (QueryBuilder $own): QueryBuilder => $own
                ->selectRaw('1')
                ->from($guest.' as own')
                ->whereColumn('own.tournament_id', $guest.'.tournament_id')
                ->whereNotNull('own.user_id')
                ->where(static fn (QueryBuilder $copied): QueryBuilder => $copied
                    ->whereColumn('own.confirmation_sent_at', $guest.'.confirmation_sent_at')
                    ->orWhere(static fn (QueryBuilder $neverSent): QueryBuilder => $neverSent
                        ->whereNull('own.confirmation_sent_at')
                        ->whereNull($guest.'.confirmation_sent_at')
                        ->whereColumn('own.email_confirmed_at', $guest.'.email_confirmed_at')
                        ->whereColumn('own.email_confirmed_at', '<>', 'own.created_at'))));
    }

    /**
     * Guests who signed up with the address, however they wrote it.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeGuestsWithAddress(Builder $query, #[\SensitiveParameter] string $email): Builder
    {
        return $query->whereNull('user_id')->whereRaw('LOWER(TRIM(guest_email)) = ?', [$email]);
    }

    /**
     * @return BelongsTo<TournamentModel, $this>
     */
    public function tournament(): BelongsTo
    {
        return $this->belongsTo(TournamentModel::class, 'tournament_id');
    }

    /**
     * @return BelongsTo<UserModel, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(UserModel::class, 'user_id');
    }

    /**
     * @return HasMany<MatchModel, $this>
     */
    public function matchesAsPlayer1(): HasMany
    {
        return $this->hasMany(MatchModel::class, 'player_1_id');
    }

    /**
     * @return HasMany<MatchModel, $this>
     */
    public function matchesAsPlayer2(): HasMany
    {
        return $this->hasMany(MatchModel::class, 'player_2_id');
    }

    /**
     * @return HasOne<StandingModel, $this>
     */
    public function standing(): HasOne
    {
        return $this->hasOne(StandingModel::class, 'participant_id');
    }

    /**
     * Get the participant's display name.
     */
    public function getParticipantNameAttribute(): string
    {
        if ($this->user !== null) {
            return $this->user->name;
        }

        return $this->guest_name ?? __('tournaments::messages.participants.unknown');
    }
}
