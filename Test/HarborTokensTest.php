<?php

require_once 'tests/units/Base.php';

use KanboardTests\units\Base;

class HarborTokensTest extends Base
{
    private const KIT_TOKENS = [
        'background', 'border', 'card', 'card-foreground', 'destructive',
        'foreground', 'muted-foreground', 'radius', 'ring', 'secondary', 'shadow-lg',
    ];

    public function testOwnCssHexOnlyAsTokenFallbacks(): void
    {
        $tokens = PLUGINS_DIR . '/Harbor/Assets/css/tokens.css';
        if (is_readable($tokens)) {
            $declarations = file_get_contents($tokens);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('~^\s*--' . $token . '\s*:~m', $declarations, $token);
            }
        }

        // Balance parentheses so token fallbacks can contain functions or nested vars.
        $tokenNames = implode('|', self::KIT_TOKENS);
        $outsideVar = preg_replace(
            '~\bvar\(\s*--(?:' . $tokenNames . ')\s*,\s*(?=[^\s)])(?:[^()]++|(?<nested>\((?:[^()]++|(?&nested))*\)))*\)~',
            'var()',
            $this->css()
        );
        preg_match_all('~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|oklch)\([^)]*\)~i', $outsideVar, $literals);
        $this->assertSame([], $literals[0], 'calendar.css contains colors outside Harbor token fallbacks');
    }

    public function testPrivatePaletteAliasesKitTokens(): void
    {
        preg_match_all('~[;{]\s*(--fc-[\w-]+)\s*:\s*([^;}]+)~', $this->css(), $declarations, PREG_SET_ORDER);
        $this->assertNotEmpty($declarations);
        $tokenNames = implode('|', self::KIT_TOKENS);
        foreach ($declarations as [, $property, $value]) {
            $this->assertMatchesRegularExpression('~^var\(\s*--(?:' . $tokenNames . ')\s*,\s*[^\s)]~', $value, $property);
        }
    }

    private function css(): string
    {
        return preg_replace('~/\*.*?\*/~s', '', file_get_contents(__DIR__ . '/../Assets/css/calendar.css'));
    }
}
