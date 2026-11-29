<?php
declare(strict_types=1);

namespace AstrX\WebSearch\Personal;

use AstrX\User\UserSession;

/**
 * What a visitor's web search adds to their query: the rules of the lens
 * they picked, then their own site preferences (which win for the same
 * host). A guest gets the lens alone.
 *
 * @phpstan-import-type Lens from Lenses
 */
final class Personalizer
{
    public function __construct(
        private readonly UserSession $session,
        private readonly SitePrefs $prefs,
        private readonly Lenses $lenses,
    ) {}

    /** The visitor's account (lowercase hex), '' for a guest. */
    public function userId(): string
    {
        return $this->session->isLoggedIn() ? $this->session->userId() : '';
    }

    /** @return Lens|null the lens with $id, if this visitor may use it */
    public function lens(int $id): ?array
    {
        return $id > 0 ? $this->lenses->usable($id, $this->userId()) : null;
    }

    /** @return list<Lens> the lenses this visitor may pick */
    public function lenses(): array
    {
        return $this->lenses->available($this->userId());
    }

    /**
     * The operators to append to the query, as one string ('' for none).
     *
     * @param Lens|null $lens
     */
    public function operators(?array $lens): string
    {
        $rules = $lens !== null ? LensRules::parse($lens['rules'])['rules'] : [];
        $uid = $this->userId();
        if ($uid !== '') {
            $rules = [...$rules, ...$this->prefs->rules($uid)];
        }
        return implode(' ', LensRules::operators($rules));
    }
}
