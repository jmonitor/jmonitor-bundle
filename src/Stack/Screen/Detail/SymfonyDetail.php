<?php

declare(strict_types=1);

namespace Jmonitor\JmonitorBundle\Stack\Screen\Detail;

use Jmonitor\JmonitorBundle\Dashboard\View\Figure;
use Jmonitor\JmonitorBundle\Dashboard\View\FigureBox;
use Jmonitor\JmonitorBundle\Stack\Check\Finding;
use Jmonitor\JmonitorBundle\Stack\Read\InstanceState;
use Jmonitor\JmonitorBundle\Stack\Reading\SymfonyReading;

final class SymfonyDetail implements DetailInterface
{
    private const FLEX = 'symfony.flex';

    public function sections(InstanceState $instance, array $findings, int $now, bool $reading = true): array
    {
        $snapshot = Sections::snapshot($instance);

        if ($snapshot === null) {
            return [];
        }

        $symfony = SymfonyReading::of($snapshot, new \DateTimeImmutable('@' . $now));
        $boxes = Sections::of($snapshot, 'symfony', $now, $reading, static fn(): array => [
            FigureBox::ofFigures('Application', [
                new Figure('Environment', Sections::value($symfony->environment)),
                new Figure('Debug', match ($symfony->debug) {
                    true => 'on',
                    false => 'off',
                    null => Sections::MISSING,
                }, mark: Sections::mark($findings, 'symfony.debug_in_prod')),
            ]),
            ...($symfony->bundles === [] ? [] : [FigureBox::ofNames('Bundles', $symfony->bundles)]),
        ]);

        if ($snapshot->result(self::FLEX) !== null) {
            array_push($boxes, ...Sections::of($snapshot, self::FLEX, $now, $reading, static fn(): array => self::recipes($symfony, $findings)));
        }

        return $boxes;
    }

    /**
     * @param list<Finding> $findings
     *
     * @return list<FigureBox>
     */
    private static function recipes(SymfonyReading $symfony, array $findings): array
    {
        $outdated = count($symfony->outdatedRecipes);
        $recipes = FigureBox::ofFigures('Flex', [new Figure('Flex recipes', match (true) {
            $outdated > 0 => Sections::unbroken($outdated . ' outdated'),
            $symfony->recipesUpToDate === true => 'up' . Sections::NBSP . 'to' . Sections::NBSP . 'date',
            default => Sections::MISSING,
        }, mark: Sections::mark($findings, 'symfony.flex_recipes'))]);

        return $outdated === 0 ? [$recipes] : [$recipes, FigureBox::ofNames('Outdated recipes', $symfony->outdatedRecipes)];
    }
}
