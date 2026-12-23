<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models;

use App\Infrastructure\Persistence\Eloquent\Concerns\DeletesCloudinaryImages;
use App\Infrastructure\Persistence\Eloquent\Concerns\HasSlug;
use App\Infrastructure\Persistence\Eloquent\Concerns\StoresInstantsInStorageTimezone;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Domain\Enums\ResultReporting;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\ValueObjects\ScoringRule;
use Modules\Tournaments\Domain\ValueObjects\StatDefinition;
use Modules\Tournaments\Domain\ValueObjects\TiebreakerDefinition;
use Modules\Tournaments\Infrastructure\PersonalData\NamedParticipants;

/**
 * @phpstan-import-type StatDefinitionData from StatDefinition
 * @phpstan-import-type ScoringRuleData from ScoringRule
 * @phpstan-import-type TiebreakerDefinitionData from TiebreakerDefinition
 *
 * @property string $id
 * @property string $event_id
 * @property string $name
 * @property string $slug
 * @property string|null $description
 * @property string|null $image_public_id
 * @property TournamentStatus $status
 * @property int|null $max_rounds
 * @property int $current_round
 * @property int|null $max_participants
 * @property int $min_participants
 * @property bool $allow_guests
 * @property bool $requires_manual_confirmation
 * @property array<string>|null $allowed_roles
 * @property bool $requires_check_in
 * @property int|null $check_in_starts_before
 * @property ResultReporting $result_reporting
 * @property string|null $game_profile_id
 * @property array<int, StatDefinitionData>|null $stat_definitions
 * @property array<int, ScoringRuleData>|null $scoring_rules
 * @property array<int, TiebreakerDefinitionData>|null $tiebreaker_config
 * @property array<string, mixed>|null $pairing_config
 * @property bool $show_participants
 * @property string $notification_email
 * @property bool $self_check_in_allowed
 * @property string|null $random_seed
 * @property string|null $participant_information
 * @property Carbon|null $registration_opens_at
 * @property Carbon|null $registration_closes_at
 * @property Carbon|null $started_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read EventModel|null $event
 * @property-read Collection<int, ParticipantModel> $participants
 * @property-read Collection<int, RoundModel> $rounds
 * @property-read Collection<int, StandingModel> $standings
 * @property-read GameProfileModel|null $gameProfile
 * @property-read Collection<int, UserModel> $organizers
 */
final class TournamentModel extends Model
{
    use DeletesCloudinaryImages;
    use HasSlug;
    use HasUuids;
    use StoresInstantsInStorageTimezone;

    /** @var array<string> */
    protected array $cloudinaryImageFields = ['image_public_id'];

    protected $table = 'tournaments_tournaments';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'event_id',
        'name',
        'slug',
        'description',
        'image_public_id',
        'status',
        'max_rounds',
        'current_round',
        'max_participants',
        'min_participants',
        'allow_guests',
        'requires_manual_confirmation',
        'allowed_roles',
        'requires_check_in',
        'check_in_starts_before',
        'result_reporting',
        'game_profile_id',
        'stat_definitions',
        'scoring_rules',
        'tiebreaker_config',
        'pairing_config',
        'show_participants',
        'notification_email',
        'self_check_in_allowed',
        'random_seed',
        'participant_information',
        'registration_opens_at',
        'registration_closes_at',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    /**
     * Only a cancelled tournament has a date of cancellation: brought back, it must not count its
     * guests' retention period from the old one.
     */
    protected static function booted(): void
    {
        self::saving(static function (self $tournament): void {
            if ($tournament->status !== TournamentStatus::Cancelled && $tournament->cancelled_at !== null) {
                $tournament->cancelled_at = null;
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => TournamentStatus::class,
            'result_reporting' => ResultReporting::class,
            'allowed_roles' => 'array',
            'allow_guests' => 'boolean',
            'requires_manual_confirmation' => 'boolean',
            'requires_check_in' => 'boolean',
            'max_rounds' => 'integer',
            'current_round' => 'integer',
            'max_participants' => 'integer',
            'min_participants' => 'integer',
            'check_in_starts_before' => 'integer',
            'registration_opens_at' => 'datetime',
            'registration_closes_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'stat_definitions' => 'array',
            'scoring_rules' => 'array',
            'tiebreaker_config' => 'array',
            'pairing_config' => 'array',
            'show_participants' => 'boolean',
            'self_check_in_allowed' => 'boolean',
        ];
    }

    /**
     * The database takes its participants with it, unseen: the notices that name them go here, or
     * nothing does.
     */
    public function delete(): ?bool
    {
        return DB::transaction(function (): ?bool {
            self::query()->whereKey($this->id)->lockForUpdate()->value('id');
            /** @var list<string> $participants */
            $participants = $this->participants()->pluck('id')->all();
            $deleted = parent::delete();
            app(NamedParticipants::class)->forget($participants);

            return $deleted;
        });
    }

    /**
     * The rule of the public listing (and of the site search): neither drafts nor cancelled tournaments.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopePubliclyListed(Builder $query): Builder
    {
        return $query->whereNotIn('status', [TournamentStatus::Draft->value, TournamentStatus::Cancelled->value]);
    }

    /**
     * Finished tournaments any member can see: the public listing's rule, with its event published
     * (the rule of the profile's counters and of the linkable records). What the activity source
     * reports and describes (core#774).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeFinishedAndShown(Builder $query): Builder
    {
        return $query
            ->publiclyListed()
            ->where('status', TournamentStatus::Finished->value)
            ->whereHas('event', static fn (Builder $event): Builder => $event->where('is_published', true));
    }

    public function getSlugEntityType(): string
    {
        return 'tournament';
    }

    protected function getSlugSourceField(): string
    {
        return 'name';
    }

    /**
     * @return BelongsTo<EventModel, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(EventModel::class, 'event_id');
    }

    /**
     * @return HasMany<ParticipantModel, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(ParticipantModel::class, 'tournament_id');
    }

    /**
     * @return HasMany<RoundModel, $this>
     */
    public function rounds(): HasMany
    {
        return $this->hasMany(RoundModel::class, 'tournament_id');
    }

    /**
     * The matches of every round.
     *
     * @return HasManyThrough<MatchModel, RoundModel, $this>
     */
    public function matches(): HasManyThrough
    {
        return $this->hasManyThrough(MatchModel::class, RoundModel::class, 'tournament_id', 'round_id');
    }

    /**
     * @return HasMany<StandingModel, $this>
     */
    public function standings(): HasMany
    {
        return $this->hasMany(StandingModel::class, 'tournament_id');
    }

    /**
     * @return BelongsTo<GameProfileModel, $this>
     */
    public function gameProfile(): BelongsTo
    {
        return $this->belongsTo(GameProfileModel::class, 'game_profile_id');
    }

    /**
     * Who organizes the tournament: they manage its surveys on the public site.
     *
     * @return BelongsToMany<UserModel, $this>
     */
    public function organizers(): BelongsToMany
    {
        return $this->belongsToMany(UserModel::class, 'tournaments_organizers', 'tournament_id', 'user_id');
    }
}
