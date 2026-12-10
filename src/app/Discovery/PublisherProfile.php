<?php
namespace Andmarruda\Lpb\Discovery;

use Andmarruda\Lpb\Exceptions\InvalidValueException;

/**
 * Who publishes a page (ADR 23): the host fills it, lpb writes it as
 * schema.org structured data and uses it in the head and in llms.txt.
 *
 * Field names follow schema.org. lpb checks shapes, never values: the
 * type is any schema.org type name the host chooses.
 */
final readonly class PublisherProfile
{
    private const KEYS = [
        'type', 'name', 'description', 'site_name', 'url', 'logo', 'image', 'telephone', 'email',
        'address', 'geo', 'opening_hours', 'area_served', 'same_as', 'price_range',
    ];

    private const ADDRESS = ['street', 'locality', 'region', 'postal_code', 'country'];

    private const DAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];

    private const DAY_NAMES = ['Mo' => 'Monday', 'Tu' => 'Tuesday', 'We' => 'Wednesday', 'Th' => 'Thursday', 'Fr' => 'Friday', 'Sa' => 'Saturday', 'Su' => 'Sunday'];

    /**
     * @param array<string, string> $address
     * @param array{latitude: float, longitude: float}|null $geo
     * @param list<array{days: list<string>, opens: string, closes: string}> $openingHours
     * @param list<string> $areaServed
     * @param list<string> $sameAs
     */
    public function __construct(
        public string $type,
        public string $name,
        public ?string $description = null,
        public ?string $siteName = null,
        public ?string $url = null,
        public ?string $logo = null,
        public ?string $image = null,
        public ?string $telephone = null,
        public ?string $email = null,
        public array $address = [],
        public ?array $geo = null,
        public array $openingHours = [],
        public array $areaServed = [],
        public array $sameAs = [],
        public ?string $priceRange = null,
    ) {
    }

    /**
     * @param array<string, mixed> $data snake_case keys; unknown keys are refused
     * @throws InvalidValueException
     */
    public static function fromArray(array $data): self
    {
        $unknown = array_diff(array_keys($data), self::KEYS);
        if ($unknown !== []) {
            throw new InvalidValueException('Unknown publisher keys: ' . implode(', ', $unknown) . '.');
        }

        $type = self::text($data['type'] ?? null) ?? 'Organization';
        if (!preg_match('/^[A-Z][A-Za-z]+$/', $type)) {
            throw new InvalidValueException("Publisher type '{$type}' is not a schema.org type name.");
        }
        $name = self::text($data['name'] ?? null) ?? throw new InvalidValueException('A publisher needs a name.');

        $address = [];
        foreach ((array) ($data['address'] ?? []) as $key => $value) {
            if (!in_array($key, self::ADDRESS, true)) {
                throw new InvalidValueException("Unknown address key '{$key}'.");
            }
            if (($value = self::text($value)) !== null) {
                $address[$key] = $value;
            }
        }

        $geo = null;
        if (isset($data['geo'])) {
            $lat = $data['geo']['latitude'] ?? null;
            $lng = $data['geo']['longitude'] ?? null;
            if (!is_numeric($lat) || !is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
                throw new InvalidValueException('geo needs a latitude and a longitude.');
            }
            $geo = ['latitude' => (float) $lat, 'longitude' => (float) $lng];
        }

        $hours = [];
        foreach ((array) ($data['opening_hours'] ?? []) as $i => $entry) {
            $days = array_values((array) ($entry['days'] ?? []));
            $opens = (string) ($entry['opens'] ?? '');
            $closes = (string) ($entry['closes'] ?? '');
            if ($days === [] || array_diff($days, self::DAYS) !== [] || !self::isTime($opens) || !self::isTime($closes)) {
                throw new InvalidValueException("opening_hours/{$i} needs days (Mo..Su), opens and closes (HH:MM).");
            }
            $hours[] = ['days' => $days, 'opens' => $opens, 'closes' => $closes];
        }

        $sameAs = array_values(array_filter(array_map(fn ($url) => self::url('same_as', $url), (array) ($data['same_as'] ?? []))));

        return new self(
            type: $type,
            name: $name,
            description: self::text($data['description'] ?? null),
            siteName: self::text($data['site_name'] ?? null),
            url: self::url('url', $data['url'] ?? null),
            logo: self::url('logo', $data['logo'] ?? null),
            image: self::url('image', $data['image'] ?? null),
            telephone: self::text($data['telephone'] ?? null),
            email: self::text($data['email'] ?? null),
            address: $address,
            geo: $geo,
            openingHours: $hours,
            areaServed: array_values(array_filter(array_map(self::text(...), (array) ($data['area_served'] ?? [])))),
            sameAs: $sameAs,
            priceRange: self::text($data['price_range'] ?? null),
        );
    }

    /**
     * The publisher as a schema.org node, with @id "#publisher" on the url.
     *
     * @param string $base Absolute URL the @id hangs from when the profile has no url
     * @return array<string, mixed>
     */
    public function toSchema(string $base): array
    {
        $node = [
            '@type' => $this->type,
            '@id' => self::id($this->url ?? $base, 'publisher'),
            'name' => $this->name,
            'description' => $this->description,
            'url' => $this->url,
            'logo' => $this->logo,
            'image' => $this->image ?? $this->logo,
            'telephone' => $this->telephone,
            'email' => $this->email,
            'priceRange' => $this->priceRange,
        ];
        if ($this->address !== []) {
            $node['address'] = array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => $this->address['street'] ?? null,
                'addressLocality' => $this->address['locality'] ?? null,
                'addressRegion' => $this->address['region'] ?? null,
                'postalCode' => $this->address['postal_code'] ?? null,
                'addressCountry' => $this->address['country'] ?? null,
            ]);
        }
        if ($this->geo !== null) {
            $node['geo'] = ['@type' => 'GeoCoordinates'] + $this->geo;
        }
        if ($this->openingHours !== []) {
            $node['openingHoursSpecification'] = array_map(fn (array $entry) => [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => array_map(fn (string $day) => self::DAY_NAMES[$day], $entry['days']),
                'opens' => $entry['opens'],
                'closes' => $entry['closes'],
            ], $this->openingHours);
        }
        if ($this->areaServed !== []) {
            $node['areaServed'] = count($this->areaServed) === 1 ? $this->areaServed[0] : $this->areaServed;
        }
        if ($this->sameAs !== []) {
            $node['sameAs'] = $this->sameAs;
        }

        return array_filter($node, fn ($value) => $value !== null);
    }

    public static function id(string $url, string $fragment): string
    {
        return strtok($url, '#') . '#' . $fragment;
    }

    private static function text(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';
        return $value === '' ? null : $value;
    }

    private static function url(string $key, mixed $value): ?string
    {
        $value = self::text($value);
        if ($value !== null && !preg_match('#^https?://[^\s/$.?\#].[^\s]*$#i', $value)) {
            throw new InvalidValueException("{$key} must be an absolute URL.");
        }
        return $value;
    }

    private static function isTime(string $value): bool
    {
        return (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value);
    }
}
