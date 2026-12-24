<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Optional names of the planned weeks (e.g. "FTP build phase 1 week 4") and days (e.g. "FTP Ride 1hr & Legs"). */
final class Version20261224215904 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add a name to the planned weeks and days';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE strava_day_plan ADD name VARCHAR(100) DEFAULT NULL');
        $this->addSql('ALTER TABLE strava_weekly_plan ADD name VARCHAR(100) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE strava_day_plan DROP name');
        $this->addSql('ALTER TABLE strava_weekly_plan DROP name');
    }
}
