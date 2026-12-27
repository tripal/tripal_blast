<?php

namespace Drupal\tripal_blast\Command;

use Drupal\Core\Database\Connection;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Cleans up expired BLAST jobs and their associated files.
 */
#[AsCommand(
  name: 'tripal-blast:clean',
  description: 'Removes expired BLAST jobs and associated files.',
  aliases: ['trp-blast-clean'],
)]
class TripalBlastCleanCommand extends Command {

  use StringTranslationTrait;

  /**
   * The Drupal database connection.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected Connection $drupalConnection;

  /**
   * The Drupal file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected FileSystemInterface $fileSystem;

  /**
   * Constructs the BLAST cleanup command.
   *
   * @param \Drupal\Core\Database\Connection $drupal_connection
   *   The Drupal database connection.
   * @param \Drupal\Core\File\FileSystemInterface $file_system
   *   The Drupal file system service.
   */
  public function __construct(
    Connection $drupal_connection,
    FileSystemInterface $file_system,
  ) {
    parent::__construct();

    $this->drupalConnection = $drupal_connection;
    $this->fileSystem = $file_system;
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption(
        'files',
        NULL,
        InputOption::VALUE_NONE,
        'Remove old files.'
      )
      ->addOption(
        'blastjob',
        NULL,
        InputOption::VALUE_NONE,
        'Remove old files and blastjob table entries.'
      )
      ->addOption(
        'tripaljob',
        NULL,
        InputOption::VALUE_NONE,
        'Remove old files, blastjob, and tripal_jobs table entries.'
      )
      ->addOption(
        'age',
        NULL,
        InputOption::VALUE_REQUIRED,
        'Maximum age of files to retain in days.',
        '7'
      )
      ->addOption(
        'silent',
        NULL,
        InputOption::VALUE_NONE,
        'Suppress status messages.'
      )
      ->setHelp(<<<'HELP'
Examples:

  dr tripal-blast:clean
    Lists the number of BLAST jobs and files older than 7 days,
    but does not remove anything.

  dr tripal-blast:clean --files
    Deletes BLAST output files older than 7 days.
    All job table entries are retained.

  dr trp-blast-clean --blastjob --age=10
    Deletes BLAST output files older than 10 days and removes
    blastjob table entries, but retains tripal_jobs table entries.
HELP
      );
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(
    InputInterface $input,
    OutputInterface $output,
  ): int {
    $option_files = (bool) $input->getOption('files');
    $option_blastjob = (bool) $input->getOption('blastjob');
    $option_tripaljob = (bool) $input->getOption('tripaljob');
    $option_age = $input->getOption('age');
    $silent = (bool) $input->getOption('silent');
    $verbose = $output->isVerbose();

    if (!is_numeric($option_age)) {
      $output->writeln('<error>The --age argument specified is not a valid number.</error>');
      return Command::FAILURE;
    }

    if ($option_age < 0) {
      $output->writeln('<error>The --age argument must be a non-negative number.</error>');
      return Command::FAILURE;
    }

    if ($option_blastjob) {
      $option_files = TRUE;
    }

    if ($option_tripaljob) {
      $option_files = TRUE;
      $option_blastjob = TRUE;
    }

    // Query BLAST jobs older than the specified age.
    $cutoff = (int) (time() - ($option_age * 86400));

    $query = $this->drupalConnection->select('tripal_jobs', 'T');
    $query->leftJoin('blastjob', 'B', '[T].job_id = [B].job_id');
    $query->condition('T.modulename', 'blast_job');
    $query->condition('T.submit_date', $cutoff, '<=');
    $query->addField('B', 'query_file', 'query_file');
    $query->addField('B', 'result_filestub', 'result_filestub');
    $query->addField('T', 'job_id', 'job_id');
    $query->addField('T', 'job_name', 'job_name');

    $results = $query->execute()->fetchAll();
    $count = count($results);

    if (!$count) {
      if (!$silent) {
        $output->writeln(
          "There are no blast jobs older than $option_age days."
        );
      }
      return Command::SUCCESS;
    }

    $files = [];
    $file_count = 0;
    $job_ids = [];

    foreach ($results as $result) {
      $job_ids[] = $result->job_id;

      // Include the original query file.
      if ($result->query_file && file_exists($result->query_file)) {
        $files[] = $result->query_file;
        $file_count++;
      }

      // Find BLAST output files.
      if (
        $result->result_filestub &&
        preg_match('/\/tripal_blast\//', $result->result_filestub)
      ) {
        $path_parts = pathinfo($result->result_filestub);

        if (is_dir($path_parts['dirname'])) {
          $outfiles = $this->fileSystem->scanDirectory(
            $path_parts['dirname'],
            '/' . $path_parts['filename'] . '/'
          );

          foreach ($outfiles as $file) {
            $files[] = $file->uri;
            $file_count++;
          }

          $files[] = $path_parts['dirname'];
        }
      }
    }

    if (!$silent) {
      $output->writeln(
        "There are $count blast jobs older than $option_age days, having $file_count output files."
      );
    }

    // Delete files.
    if ($files) {
      if ($option_files) {
        foreach ($files as $file) {
          $label = is_dir($file) ? 'directory' : 'file';

          if ($verbose) {
            $output->writeln("Removing $label \"$file\".");
          }

          try {
            if ($label === 'file') {
              $this->fileSystem->delete($file);
            }
            else {
              $this->fileSystem->rmdir($file);
            }
          }
          catch (\Exception $e) {
            $output->writeln(
              "<error>Failed to delete $label \"$file\": {$e->getMessage()}</error>"
            );
          }
        }
      }
      else {
        $output->writeln(
          'No parameters provided, no files or jobs will be removed.'
        );
      }
    }

    // Delete BLAST job records from public.blastjob.
    if ($option_blastjob && $job_ids) {
      if (!$silent) {
        $output->writeln(
          'Removing ' . count($job_ids) . ' blastjob table entries.'
        );
      }

      $this->drupalConnection->delete('blastjob')
        ->condition('job_id', $job_ids, 'IN')
        ->execute();
    }

    // Delete Tripal job records from public.tripal_jobs.
    if ($option_tripaljob && $job_ids) {
      if (!$silent) {
        $output->writeln(
          'Removing ' . count($job_ids) . ' tripal_jobs table entries.'
        );
      }

      $this->drupalConnection->delete('tripal_jobs')
        ->condition('job_id', $job_ids, 'IN')
        ->execute();
    }

    return Command::SUCCESS;
  }

}
