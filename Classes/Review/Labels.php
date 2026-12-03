<?php

declare(strict_types=1);

namespace CodeQ\WorkspaceReview\Review;

/*
 * This file is part of the CodeQ.WorkspaceReview package.
 */

use Neos\Flow\Annotations as Flow;
use Neos\Flow\I18n\EelHelper\TranslationHelper;
use Neos\Flow\I18n\Locale;
use Neos\Flow\I18n\Translator;
use Neos\Neos\Service\UserService;

/**
 * Translations in the backend user's interface language and the plain-text
 * cleanup every label of the review goes through.
 */
#[Flow\Scope('singleton')]
class Labels
{
    private const ICON_FALLBACK = 'fas fa-file';

    #[Flow\Inject]
    protected Translator $translator;

    #[Flow\Inject]
    protected UserService $userService;

    private ?Locale $interfaceLocale = null;

    /**
     * Translates an id of this package's Main.xlf.
     *
     * @param array<int|string, mixed> $arguments
     */
    public function own(string $id, array $arguments = []): string
    {
        try {
            return (string)$this->translator->translateById($id, $arguments, null, $this->interfaceLocale(), 'Main', 'CodeQ.WorkspaceReview');
        } catch (\Exception) {
            return $id;
        }
    }

    /**
     * Translates a "Package:Source:id" shorthand; any other string is returned as is.
     */
    public function shorthand(string $label): string
    {
        if (preg_match(TranslationHelper::I18N_LABEL_ID_PATTERN, $label) !== 1) {
            return $label;
        }
        [$package, $source, $id] = explode(':', $label, 3);
        try {
            return (string)($this->translator->translateById($id, [], null, $this->interfaceLocale(), str_replace('.', '/', $source), $package) ?? $label);
        } catch (\Exception) {
            return $label;
        }
    }

    /**
     * Strips markup and decodes entities, so labels read "&" and not "&amp;".
     */
    public static function clean(string $label): string
    {
        $label = html_entity_decode(strip_tags($label), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace('/[\x{00A0}\s]+/u', ' ', $label) ?? '');
    }

    /**
     * Turns a node type's "ui.icon" into Font Awesome classes the way the
     * backend does: "globe" and "icon-globe" become "fas fa-globe".
     */
    public static function iconClass(?string $icon): string
    {
        $icon = trim((string)$icon);
        if ($icon === '') {
            return self::ICON_FALLBACK;
        }
        if (str_contains($icon, ' ')) {
            return $icon;
        }
        if (str_starts_with($icon, 'icon-')) {
            $icon = substr($icon, 5);
        }
        if (!str_starts_with($icon, 'fa-')) {
            $icon = 'fa-' . $icon;
        }
        return 'fas ' . $icon;
    }

    private function interfaceLocale(): ?Locale
    {
        if ($this->interfaceLocale === null) {
            try {
                $this->interfaceLocale = new Locale((string)$this->userService->getInterfaceLanguage());
            } catch (\Exception) {
                return null;
            }
        }
        return $this->interfaceLocale;
    }
}
