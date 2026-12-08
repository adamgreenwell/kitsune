<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Kitsune\Core\Filament\Schemas;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Filament\Forms\Components\DateTimePicker;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;
use Illuminate\Support\Carbon;
use Kitsune\Core\Settings\SiteTimezone;

/** @internal Use SiteTime::picker() to build the admin picker. */
final class SiteDateTimePicker extends DateTimePicker
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->afterStateUpdated(static function (self $component): void {
            if ($component->unchangedInstant($component->getRawState()) === null) {
                $component->forgetInstant();
            }
        });

        $this->rule(static fn (self $component): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($component): void {
            $form = $component->timeForm();
            $timezone = SiteTimezone::current();

            if ($form !== null && $form['timezone'] !== $timezone) {
                $fail('kitsune::fields.timezone_changed')->translate();

                return;
            }

            if (! is_string($value) || $component->unchangedInstant($value) !== null) {
                return;
            }

            $asUtc = self::wallTimeAsUtc($value);
            if ($asUtc === null) {
                $fail('kitsune::fields.invalid_wall_time')->translate();

                return;
            }

            $matches = self::matchingInstants($asUtc, new DateTimeZone($timezone));
            if (count($matches) !== 1) {
                $fail($matches === [] ? 'kitsune::fields.skipped_wall_time' : 'kitsune::fields.repeated_wall_time')->translate();
            }
        });
    }

    /** @return array<StateCast> */
    public function getDefaultStateCasts(): array
    {
        $casts = parent::getDefaultStateCasts();
        $dateTimeCast = array_pop($casts);
        assert($dateTimeCast instanceof StateCast);

        $casts[] = new class($this, $dateTimeCast) implements StateCast
        {
            public function __construct(private SiteDateTimePicker $picker, private StateCast $cast) {}

            public function get(mixed $state): mixed
            {
                return $this->picker->unchangedInstant($state) ?? $this->picker->applicationValue($state) ?? $this->cast->get($state);
            }

            public function set(mixed $state): mixed
            {
                $wall = $this->cast->set($state);
                $this->picker->rememberInstant($state, $wall);

                return $wall;
            }
        };

        return $casts;
    }

    /** @internal Called by the state cast when a record or default fills the form. */
    public function rememberInstant(mixed $state, mixed $wall): void
    {
        $host = $this->getLivewire();
        if (! property_exists($host, 'siteTimeForms')) {
            return;
        }

        $root = $this->formPath();
        $host->siteTimeForms[$root] ??= ['timezone' => SiteTimezone::current(), 'fields' => []];

        $field = $this->getStatePath() ?? '';
        unset($host->siteTimeForms[$root]['fields'][$field]);

        if ((! is_string($state) && ! $state instanceof DateTimeInterface) || ! is_string($wall)) {
            return;
        }

        $instant = Carbon::parse($state, (string) config('app.timezone'));

        $host->siteTimeForms[$root]['fields'][$field] = ['wall' => self::wall($wall), 'instant' => $this->formatInstant($instant)];
    }

    /** @internal Called by the state cast after validation. */
    public function unchangedInstant(mixed $state): ?string
    {
        $field = ($this->timeForm()['fields'] ?? [])[$this->getStatePath() ?? ''] ?? null;

        return is_string($state) && $field !== null && $field['wall'] === self::wall($state) ? $field['instant'] : null;
    }

    /** @internal Convert an entered wall time that identifies exactly one instant. */
    public function applicationValue(mixed $state): ?string
    {
        if (! is_string($state)) {
            return null;
        }

        $asUtc = self::wallTimeAsUtc($state);
        if ($asUtc === null) {
            return null;
        }

        $matches = self::matchingInstants($asUtc, new DateTimeZone(SiteTimezone::current()));
        if (count($matches) !== 1) {
            return null;
        }

        return $this->formatInstant($matches[0]);
    }

    private function formatInstant(DateTimeInterface $value): string
    {
        $zone = new DateTimeZone((string) config('app.timezone'));
        $local = DateTimeImmutable::createFromInterface($value)->setTimezone($zone);
        $format = $this->getFormat();

        if ($format === 'Y-m-d H:i:s') {
            if ($local->format('u') !== '000000') {
                $format .= '.u';
            }

            $asUtc = $local->setTimezone(new DateTimeZone('UTC'))->setTimestamp($local->getTimestamp() + $local->getOffset());
            if (count(self::matchingInstants($asUtc, $zone)) > 1) {
                $format .= 'P';
            }
        }

        return $local->format($format);
    }

    /** @return list<DateTimeImmutable> */
    private static function matchingInstants(DateTimeImmutable $wall, DateTimeZone $zone): array
    {
        $epoch = $wall->getTimestamp();
        // Treat the wall clock as UTC and try the offsets on both sides of any nearby transition.
        $window = 48 * 60 * 60;
        $offsets = array_unique(array_column($zone->getTransitions($epoch - $window, $epoch + $window) ?: [], 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $local = $wall->setTimestamp($epoch - $offset)->setTimezone($zone);
            if ($local->format('Y-m-d H:i:s') === $wall->format('Y-m-d H:i:s')) {
                $matches[] = $local;
            }
        }

        return $matches;
    }

    private function forgetInstant(): void
    {
        $host = $this->getLivewire();
        if (property_exists($host, 'siteTimeForms')) {
            unset($host->siteTimeForms[$this->formPath()]['fields'][$this->getStatePath() ?? '']);
        }
    }

    /** @return array{timezone: string, fields: array<string, array{wall: string, instant: string}>}|null */
    private function timeForm(): ?array
    {
        $host = $this->getLivewire();

        return property_exists($host, 'siteTimeForms') ? ($host->siteTimeForms[$this->formPath()] ?? null) : null;
    }

    private function formPath(): string
    {
        return $this->getRootContainer()->getStatePath() ?? '';
    }

    private static function wall(string $value): string
    {
        $value = str_replace('T', ' ', $value);

        return strlen($value) === 16 ? $value.':00' : $value;
    }

    private static function wallTimeAsUtc(string $value): ?DateTimeImmutable
    {
        $wall = self::wall($value);
        if (! preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $wall)) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $wall, new DateTimeZone('UTC'));

        return $parsed !== false && $parsed->format('Y-m-d H:i:s') === $wall ? $parsed : null;
    }
}
