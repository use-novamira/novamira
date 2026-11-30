<?php

// SPDX-FileCopyrightText: 2026 Ovation S.r.l. <dev@novamira.ai>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

// Stands in for an older PHP-Parser that another plugin loaded first: its factory answers to the
// library's original class name and lacks the methods Novamira's code check calls.

namespace PhpParser;

final class ParserFactory
{
    public function create(int $kind): never
    {
        throw new \LogicException('The code check reached another copy of the parser.');
    }
}
