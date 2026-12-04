<?php

namespace Drupal\tripal_blast\Form;

use Drupal\Component\Utility\Environment;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\InvokeCommand;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Url;
use Drupal\tripal_blast\Services\TripalBlastDatabaseService;
use Drupal\tripal_blast\Services\TripalBlastJobService;
use Drupal\tripal_blast\Services\TripalBlastProgramHelper;
use Drupal\tripal_blast\Services\TripalBlastProgramBlastn;
use Drupal\tripal_blast\Services\TripalBlastProgramBlastp;
use Drupal\tripal_blast\Services\TripalBlastProgramBlastx;
use Drupal\tripal_blast\Services\TripalBlastProgramTblastn;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Define Tripal BLAST form.
 */
class TripalBlastForm extends FormBase {

  /**
   * Current user.
   *
   * @var Drupal\Core\Session\AccountProxyInterface
   */
  protected AccountProxyInterface $currentUser;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The file repository service.
   *
   * @var \Drupal\file\FileRepositoryInterface
   */
  protected FileRepositoryInterface $fileRepository;

  /**
   * The blast database service which is part of this module.
   *
   * @var Drupal\tripal_blast\Services\TripalBlastDatabaseService
   */
  protected TripalBlastDatabaseService $databaseService;

  /**
   * The blast job service which is part of this module.
   *
   * @var Drupal\tripal_blast\Services\TripalBlastJobService
   */
  protected TripalBlastJobService $jobService;

  /**
   * Will hold the four blast program services as a keyed array.
   *
   * Keys will be: 'blastn', 'blastp', 'blastx', 'tblastn'.
   * The classes of the values will be:
   * - Drupal\tripal_blast\Services\TripalBlastProgramBlastn
   * - Drupal\tripal_blast\Services\TripalBlastProgramBlastp
   * - Drupal\tripal_blast\Services\TripalBlastProgramBlastx
   * - Drupal\tripal_blast\Services\TripalBlastProgramTblastn.
   *
   * @var array
   */
  protected array $programServices;

  /**
   * TripalBlastForm class constructor.
   *
   * Prepares injected services.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    MessengerInterface $messenger,
    RequestStack $request_stack,
    AccountProxyInterface $current_user,
    EntityTypeManagerInterface $entity_type_manager,
    TripalBlastDatabaseService $database_service,
    TripalBlastJobService $job_service,
    TripalBlastProgramBlastn $blastn_service,
    TripalBlastProgramBlastp $blastp_service,
    TripalBlastProgramBlastx $blastx_service,
    TripalBlastProgramTblastn $tblastn_service,
  ) {
    $this->configFactory = $config_factory;
    $this->messenger = $messenger;
    $this->requestStack = $request_stack;
    $this->currentUser = $current_user;
    $this->entityTypeManager = $entity_type_manager;
    $this->databaseService = $database_service;
    $this->jobService = $job_service;
    $this->programServices['blastn'] = $blastn_service;
    $this->programServices['blastp'] = $blastp_service;
    $this->programServices['blastx'] = $blastx_service;
    $this->programServices['tblastn'] = $tblastn_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('messenger'),
      $container->get('request_stack'),
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('tripal_blast.database_service'),
      $container->get('tripal_blast.job_service'),
      $container->get('tripal_blast.program_blastn'),
      $container->get('tripal_blast.program_blastp'),
      $container->get('tripal_blast.program_blastx'),
      $container->get('tripal_blast.program_tblastn'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'tripalblastform';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, $query = NULL, $db = NULL) {
    // Add a warning, if need be (to be used for temporary message
    // like down-for-maintenance).
    $config_warning_text = $this->configFactory->get('tripal_blast.settings')
      ->get('tripal_blast_config_notification.warning_text');

    if ($config_warning_text) {
      $form['config_warning'] = [
        '#type' => 'inline_template',
        '#theme' => 'theme-tripal-blast-message',
        '#data' => [
          'message' => $config_warning_text,
          'type' => 'warning',
        ],
      ];
    }

    // The php system-wide file upload limit.
    $file_upload_max_size = Environment::getUploadMaxSize();

    // Attach library - service, style and JS.
    $form['#attached']['library'][] = 'tripal_blast/tripal-blast-programs';

    // If the path to the blast binary has not been configured, and it
    // is not availabe in the system PATH, then we will not
    // show the form to the user. Use blastn to test.
    $config = $this->configFactory->get('tripal_blast.settings');
    $blast_path = $config->get('tripal_blast_config_general.path');
    $program = $blast_path . 'blastn';
    $output = shell_exec("command -v '" . $program . "'");
    if (!$output) {
      $form['config_error'] = [
        '#markup' => '<strong>'
        . $this->t('The blast program path has not yet been configured by the site admin')
        . '</strong>',
      ];
      return $form;
    }

    // Set the BLAST variables.
    $query_type = $query;
    $db_type = $db;
    $blast_program = $this->databaseService->getProgramName($query, $db);

    $form['query_type'] = [
      '#type' => 'hidden',
      '#value' => $query_type,
    ];

    $form['db_type'] = [
      '#type' => 'hidden',
      '#value' => $db_type,
    ];

    $form['blast_program'] = [
      '#type' => 'hidden',
      '#value' => $blast_program,
    ];

    // Defaults.
    $defaults = [
      'FASTA' => NULL,
      'SELECT_DB' => NULL,
    ];

    // Edit and Resubmit functionality.
    // We want to pull up the details from a previous blast and fill them in
    // as defaults for this blast.
    // @todo handle file uploads better; currently for the query we put the
    // file contents in the text area causing reupload and we simply do not
    // support re-using of an uploaded target.
    $resubmit = $this->requestStack
      ->getCurrentRequest()
      ->query
      ->get('resubmit');
    if ($resubmit) {
      $job_id = $this->jobService->jobsBlastRevealSecret($resubmit);
      $prev_blast = $this->jobService->jobsGetJobByJobId($job_id);

      if (!isset($prev_blast->blastdb->nid)) {
        // First of all warn if the uploaded their search target last time
        // since we don't support that now.
        $form['reupload_warning'] = [
          '#type' => 'inline_template',
          '#theme' => 'theme-tripal-blast-message',
          '#data' => [
            'message' => 'You will need to re-upload your Search Target database.',
            'type' => 'warning',
          ],
        ];
      }
      else {
        // And if they didn't upload a target then set a default for
        // the select list.
        $defaults['SELECT_DB'] = $prev_blast->blastdb->nid;
      }

      // Finally set a default for the query. Since we don't support defaults
      // for file uploads, we need to get the contents of the file and put
      // them in our textarea.
      if (is_readable($prev_blast->files->query)) {
        $defaults['FASTA'] = file_get_contents($prev_blast->files->query);
      }
      else {
        // There should always be a query file (both if uploaded or not)
        // so if we cant find it, then it must have been cleaned up.
        // :-( -- warn the user.
        $form['reupload_warning'] = [
          '#type' => 'inline_template',
          '#theme' => 'theme-tripal-blast-message',
          '#data' => [
            'message' => 'Unable to retrieve previous query sequence; please re-upload it.',
            'type' => 'error',
          ],
        ];
      }

      // Finally save the previous blast details for use by the advanced
      // option forms.
      $form_state->setValue('prev_blast', $prev_blast);
    }

    // Set the title to be more Researcher friendly.
    $page_title = [
      '@query' => ucfirst($query_type),
      '@program' => ucfirst($db_type),
      '@name' => $blast_program,
    ];
    $form['#title'] = $this->t('@query to @program BLAST (@name)', $page_title);

    // CHOOSE RECENT BLAST RESULTS
    // ---------------------------.
    $jobs = $this->jobService->jobsCountRecentJobs();

    if ($jobs) {
      $form['A'] = [
        '#type' => 'details',
        '#title' => $this->t('See Results from a Recent BLAST'),
        '#open' => FALSE,
      ];

      $form['A']['recent_job'] = $this->jobService->jobsCreateTable([$blast_program]);
    }

    // NEW BLAST
    // ---------
    // # FIELDSET/DETAILS: MAIN.
    $form['B'] = [
      '#type' => 'details',
      '#title' => $this->t('Request a New BLAST'),
      '#open' => TRUE,
    ];

    // NUCLEOTIDE QUERY
    // ................
    $form['B']['query'] = [
      '#type' => 'details',
      '#title' => $this->t('Enter %type Query Sequence', ['%type' => $query]),
      '#open' => TRUE,
      '#description' => $this->t('Enter one or more queries in the top text box. It
          may contain a single sequence or a list of sequences and the data must be in <a href="@formaturl">FASTA format</a>.',
          ['@formaturl' => 'http://www.ncbi.nlm.nih.gov/BLAST/blastcgihelp.shtml']),
    ];

    //
    // # FIELD: SHOW EXAMPLE.
    // Checkbox to show an example.
    $form['B']['query']['example_sequence'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show an Example Sequence'),
      '#ajax' => [
        'callback' => '::ajaxShowExampleSequenceCallback',
        'wrapper'  => 'tripal-blast-wrapper-ajax-fasta-textarea',
      ],
      '#prefix' => '<div id="tripal-blast-wrapper-checkbox-example-sequence">',
      '#suffix' => '</div>',
    ];

    //
    // # FIELD: FASTA.
    // Textfield for submitting a mult-FASTA query
    $form['B']['query']['FASTA'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Enter FASTA sequence(s)'),
      '#description' => $this->t('Enter query sequence(s) in the text area.'),
      '#default_value' => $defaults['FASTA'],
      '#prefix' => '<div id="tripal-blast-wrapper-ajax-fasta-textarea">',
      '#suffix' => '</div>',
    ];

    // We don't current support this well so disabling for now.
    $config_query_upload = $this->configFactory->get('tripal_blast.settings')
      ->get('tripal_blast_config_upload.allow_query') ?? TRUE;
    // Anonymous users cannot upload files. Show only if logged in.
    if ($config_query_upload && $this->currentUser->id()) {
      // Upload a file as an alternative to enter a query sequence.
      $form['B']['query']['upload'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Or upload your own query FASTA:'),
      ];

      //
      // # FIELD: HTML5 QUERY FILE UPLOAD.
      // Upload a file as an alternative to entering a query sequence.
      $form['B']['query']['upload']['description'] = [
        '#markup' => '<div class="tripal-importer-describe-upload">' .
        $this->t('The file should be a plain-text FASTA
          (.fasta, .fas, .fa, .fna, .faa) file. In other words, it cannot have formatting as is the
          case with MS Word (.doc, .docx) or Rich Text Format (.rtf). It cannot be greater
          than %max_size in size. <strong>Don\'t forget to press the Upload File button before
          attempting to submit your BLAST.</strong>',
          ['%max_size' => round($file_upload_max_size / 1024 / 1024, 1) . 'MB'])
        . '</div>',
      ];

      $form['B']['query']['upload']['UPLOAD'] = [
        '#type' => 'html5_file',
        '#description' => '',
        '#usage_type' => 'tripal_blast_query',
        '#usage_module' => 'tripal_blast',
        '#usage_id' => 0,
        '#allowed_types' => ['fasta', 'fas', 'fa', 'fna', 'faa'],
      ];
    }

    // BLAST DATABASE
    // ..............
    $config_target_upload = $this->configFactory->get('tripal_blast.settings')
      ->get('tripal_blast_config_upload.allow_target');

    $is_target_upload_true = $config_target_upload ?? FALSE;
    $note_target_upload = ($is_target_upload_true)
        ? ('&nbsp;' . $this->t('You can also use the browse button to upload a file from your local disk.
          The file may contain a single sequence or a list of sequences.'))
        : '';

    $form['B']['db'] = [
      '#type' => 'details',
      '#title' => $this->t('Choose Search Target'),
      '#open' => TRUE,
      '#description' => $this->t('Choose from one of the %type BLAST databases listed below.@note',
        ['@note' => $note_target_upload, '%type' => $query]),
    ];

    //
    // # FIELD: SELECT DATABASE.
    $blast_db = $this->databaseService->getDatabaseByType($db_type);
    $form['B']['db']['SELECT_DB'] = [
      '#type' => 'select',
      '#title' => $this->t('%type BLAST Databases:', ['%type' => ucfirst($query)]),
      '#options' => $blast_db,
      '#empty_option' => $this->t('Select a Dataset'),
      '#default_value' => $defaults['SELECT_DB'],
    ];

    $config_target_upload = $this->configFactory->get('tripal_blast.settings')
      ->get('tripal_blast_config_upload.allow_target') ?? TRUE;
    // Anonymous users cannot upload files. Show only if logged in.
    if ($config_target_upload && $this->currentUser->id()) {

      //
      // # FIELD: HTML5 TARGET FILE UPLOAD.
      // Upload a file as an alternative to selecting a database.
      $form['B']['db']['upload'] = [
        '#type' => 'fieldset',
        '#title' => $this->t('Or upload your own dataset:'),
      ];

      // # FIELD: FILE UPLOAD.
      $form['B']['db']['upload']['description'] = [
        '#markup' => '<div class="tripal-importer-describe-upload">' .
        $this->t('The file should be a plain-text FASTA
          (.fasta, .fas, .fa, .fna, .faa) file. In other words, it cannot have formatting as is the
          case with MS Word (.doc, .docx) or Rich Text Format (.rtf). It cannot be greater
          than %max_size in size. <strong>Don\'t forget to press the Upload File button before
          attempting to submit your BLAST.</strong>',
          ['%max_size' => round($file_upload_max_size / 1024 / 1024, 1) . 'MB'])
        . '</div>',
      ];

      $form['B']['db']['upload']['DBUPLOAD'] = [
        '#type' => 'html5_file',
        '#description' => '',
        '#usage_type' => 'tripal_blast_target',
        '#usage_module' => 'tripal_blast',
        '#usage_id' => 1,
        '#allowed_types' => ['fasta', 'fas', 'fa', 'fna', 'faa'],
      ];
    }

    // ADVANCED OPTIONS
    // ................
    // These options will be different depending upon the program selected.
    // Therefore, allow for program-specific callbacks to populate these
    // options.
    // Load program specific service that creates advanced option fields.
    $programs_service = $this->programServices[$blast_program];

    $form_alter = $programs_service->formOptions([]);
    array_push($form['B'], $form_alter);
    unset($form_alter);

    $form['B']['submit'] = [
      '#type' => 'submit',
      '#default_value' => ' BLAST ',
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * Validate BLAST request.
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $blast_program = $form_state->getValue('blast_program');
    $query_type = $form_state->getValue('query_type');

    $file_upload_max_size = Environment::getUploadMaxSize();

    // VALIDATE QUERY
    // --------------.
    // @todo We are currently not validating uploaded files are valid FASTA.
    // First check to see if we have an upload & if so then validate it.
    $file = NULL;
    $fld_file_query_value = $form_state->getValue('UPLOAD');

    if ($fld_file_query_value) {
      $file = $this->entityTypeManager->getStorage('file')->load($fld_file_query_value);
    }

    $fld_fasta_value = $form_state->getValue('FASTA');
    if (is_object($file)) {
      // If the $file is populated then this a newly uploaded, temporary file.
      $form_state->setValue('qFlag', 'upQuery');

      $file_uri = $file->getFileUri();
      $form_state->setValue('upQuery_path', $file_uri);
    }
    elseif (!empty($fld_fasta_value)) {
      // Otherwise there was no file uploaded.
      // Check if there was a query sequence entered in the texfield.
      $is_valid_fasta = TripalBlastProgramHelper::programValidateFastaSequence($query_type, $fld_fasta_value);

      if ($is_valid_fasta) {
        $form_state->setValue('qFlag', 'seqQuery');
      }
      else {
        // Check to ensure that the query sequence entered is valid FASTA.
        // ERROR.
        $form_state->setErrorByName('query', $this->t('The file should be a plain-text FASTA
          (.fasta, .fna, .fa, .fas) file. In other words, it cannot have formatting as is the
          case with MS Word (.doc, .docx) or Rich Text Format (.rtf). It cannot be greater
          than %max_size in size. <strong>Don\'t forget to press the Upload button before
          attempting to submit your BLAST.</strong>', ['%max_size' => round($file_upload_max_size / 1024 / 1024, 1) . 'MB']));
      }
    }
    else {
      // Otherwise they didn't enter a query!!
      // ERROR.
      $form_state->setErrorByName('query', $this->t('No query sequence given.
        Only raw sequence or sequence of type FASTA can be read.
        Enter sequence in the box provided or upload a plain text file.'));
    }

    // VALIDATE DATABASE
    // -----------------.
    // @todo We are currently not validating uploaded files are valid FASTA.
    // First check to see if we have an upload & if so then validate it.
    $fld_file_db_value = $form_state->getValue('DBUPLOAD');
    $fld_select_db_value = $form_state->getValue('SELECT_DB');

    if ($fld_file_db_value) {
      $file = $this->entityTypeManager->getStorage('file')->load($fld_file_db_value);

      if (is_object($file)) {
        // If the $file is populated then this is a newly uploaded,
        // temporary file.
        $form_state->setValue('dbFlag', 'upDB');

        $file_uri = $file->getFileUri();
        $form_state->setValue('upDB_path', $file_uri);
      }
      elseif (empty($fld_select_db_value)) {
        // Otherwise there was no file uploaded.
        // Check if there was a database choosen from the list instead.
        $form_state->setValue('dbFlag', 'blastdb');
      }
      else {
        // Otherwise they didn't select a database!!
        // ERROR.
        $form_state->setErrorByName('db', $this->t('No database selected. Either choose a database
          from the list or upload one of your own.'));
      }
    }
    elseif (!empty($fld_select_db_value)) {
      // Otherwise there was no file uploaded.
      // Check if there was a database choosen from the list instead.
      $form_state->setValue('dbFlag', 'blastdb');

    }
    else {
      // Otherwise they didn't select a database!!
      // ERROR.
      $form_state->setErrorByName('db', $this->t('No database selected. Either choose a database
        from the list or upload one of your own.'));
    }

    // VALIDATE ADVANCED OPTIONS
    // -------------------------.
    $programs_service = $this->programServices[$blast_program];
    $validate_fields = $programs_service->formFieldNames();

    foreach ($validate_fields as $field_name => $field_validators) {
      $fld_value = $form_state->getValue($field_name);

      if (count($field_validators) > 0) {
        foreach ($field_validators as $validator) {
          $is_valid = TripalBlastProgramHelper::programValidateValue($fld_value, $validator);

          if ($is_valid['result'] == FALSE) {
            $form_state->setErrorByName($field_name, $is_valid['message']);
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   *
   * Save/Create a BLAST job request.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $error = FALSE;
    $db_type = $form_state->getValue('db_type');
    $mdb_type = ($db_type == 'nucleotide') ? 'nucl' : 'prot';

    // Let's start by collecting the information from the form submission.
    $blast_submission = [];
    $blast_submission['blast_program'] = $blast_program = $form_state->getValue('blast_program');

    // Create a unique directory for this job's input and output.
    $timestamp = date('Ymd_His');
    $unique_dir = $this->jobService->createJobDirectory();
    if (!$unique_dir) {
      return;
    }
    $blast_submission['result_filestub'] = $unique_dir . '/' . $timestamp . '.blast';

    // QUERY
    // -----
    // BLAST can only take the query as a file, therefore, if it was
    // submitted via the textfield we need to create a file containing
    // the submitted sequence.
    $var_qflag_value = $form_state->getValue('qFlag') ?? NULL;
    if ($var_qflag_value) {
      if ($var_qflag_value == 'seqQuery') {
        $seq_content = $form_state->getValue('FASTA');
        $query_file = $unique_dir . '/' . $timestamp . '.query.fasta';
        $blast_submission['query_file'] = $query_file;
        file_put_contents($blast_submission['query_file'], trim($seq_content));
      }
      elseif ($var_qflag_value == 'upQuery') {
        $blast_submission['query_file'] = $form_state->getValue('upQuery_path');
      }
    }

    // TARGET
    // ------
    // If the user selected an existing BLAST database then supply that.
    $target_blastdb = $form_state->getValue('SELECT_DB');
    if (!empty($target_blastdb)) {
      $blast_submission['target_blastdb'] = $target_blastdb;
    }
    // If the BLAST database was uploaded then we need to format it to make
    // it compatible with blast.
    elseif ($form_state->getValue('dbFlag') == 'upDB') {

      // Since we only support using the -db flag (not -subject) we need
      // to create a blast database for the FASTA uploaded.
      // NOTE: We can't support subject because we need to generate the
      // ASN.1+ format to provide multiple download type options from the
      // same BLAST.
      $blastdb_with_path = $form_state->getValue('upDB_path');
      // This path will be in the user's directory, e.g.
      // /var/www/drupal/web/sites/default/files/tripal/users/1/file.fna.
      $blast_submission['target_file'] = $blastdb_with_path;

      $config_blast_path = $this->configFactory->get('tripal_blast.settings')
        ->get('tripal_blast_config_general.path');

      $makeblast_db = $config_blast_path . 'makeblastdb';
      $result = NULL;
      exec(escapeshellarg($makeblast_db) . ' -in ' . escapeshellarg($blastdb_with_path) . ' -dbtype ' . escapeshellarg($mdb_type) . ' -parse_seqids 2>&1', $result);

      // Check that the BLAST database was made correctly.
      $result = implode('<br />', $result);
      if (preg_match('/Error/', $result)) {
        $this->messenger->addError($this->t('Unable to generate a BLAST database from your uploaded FASTA sequence.
          Please check that your file is a valid FASTA file and that if your sequence headers include pipes (i.e.: | )
          they adhere to <a href="@ncbi_standard" target="_blank">NCBI Standard</a>.', ['@ncbi_standard' => 'http://www.ncbi.nlm.nih.gov/books/NBK21097/table/A632/?report=objectonly']));

        $error = TRUE;
      }
    }
    else {
      // Otherwise, the user didn't select a database and didn't upload
      // one either.
      $this->messenger->addError($this->t('No BLAST database selected. Either choose a database
        from the list or upload one of your own.'));

      $error = TRUE;
    }

    // ADVANCED OPTIONS
    // ----------------
    // Now let each program process its own advanced options.
    $programs_service = $this->programServices[$blast_program];
    $advanced_field_names = $programs_service->formFieldNames();
    $advanced_field_values = [];

    foreach (array_keys($advanced_field_names) as $field_name) {
      $advanced_field_values[$field_name] = $form_state->getValue($field_name);
    }

    $field_value_blast_key = $programs_service->formFieldBlastKey($advanced_field_values);
    $advanced_options = ($field_value_blast_key) ? $field_value_blast_key : ['none' => 0];

    $blast_submission['options'] = $advanced_options;

    $job_id = NULL;
    $uuid = NULL;

    // SUBMIT JOB TO TRIPAL
    // ---------------------.
    if ($error) {
      // Delete the output directory created for this job.
      // If query sequence was entered into the form field, delete the
      // temporary query file also.
      $query_file = $unique_dir . '/' . $timestamp . '.query.fasta';
      if (file_exists($query_file)) {
        unlink($query_file);
      }
      rmdir($unique_dir);
    }
    else {

      // Actually submit the job.
      try {
        $job_parameters = $this->jobService->createBlastJob($blast_submission);
        if ($job_parameters) {
          $job_id = $job_parameters['job_id'] ?? NULL;
          $uuid = $job_parameters['uuid'] ?? NULL;
        }
      }
      catch (\Exception $e) {
        $this->messenger->addError($this->t('Unable to submit the BLAST job. The error was: @error', ['@error' => $e->getMessage()]));
      }
    }

    if ($job_id) {
      // Add it to the recent jobs list.
      if (!isset($_SESSION['blast_jobs'])) {
        $_SESSION['blast_jobs'] = [];
      }
      $_SESSION['blast_jobs'][] = $uuid;

      // NOTE: Originally there was a call to tripal_launch_jobs() here.
      // That should NEVER be done since it runs possibly long jobs in the page
      // load causing time-out issues. If you do not want to run tripal jobs
      // manually, look into setting up a cron job to launch the tripal jobs
      // on a specified schedule.
      // Redirect to the BLAST results page using form redirection
      // (no direct send).
      $go = '/blast/report/' . $uuid;
      $url = Url::fromUserInput($go);
      $form_state->setRedirectUrl($url);
    }
  }

  /**
   * AJAX callback in advanced options field.
   */
  public function ajaxFieldUpdateCallback(array &$form, FormStateInterface $form_state) {
    $blast_program = $form_state->getValue('blast_program');
    $mm_set = $form_state->getValue('M&MScores');
    $gap_cost_options = TripalBlastProgramHelper::programGetGapCost($blast_program, $mm_set);

    $response = new AjaxResponse();
    $response->addCommand(new InvokeCommand(NULL, 'ajaxFieldUpdateCallback', [$gap_cost_options]));

    return $response;
  }

  /**
   * AJAX callback, update FASTA text field to contain example FASTA sequence.
   */
  public function ajaxShowExampleSequenceCallback(array &$form, FormStateInterface $form_state) {
    $query_type = $form_state->getValue('query_type');

    // Fetch FASTA example sequence from configruation.
    $sequence_example = $this->configFactory->get('tripal_blast.settings')
      ->get('tripal_blast_config_sequence.' . $query_type);

    // CHECKBOX:
    $fld_name_show_example = 'example_sequence';
    $fld_value_show_example = $form_state->getValue($fld_name_show_example);

    // FASTA FIELD:
    $fld_name_fasta = 'FASTA';
    $fld_value = '';
    $fld_note = $this->t('Enter query sequence(s) in the text area.');

    // Checkbox - TRUE or FALSE.
    if ($fld_value_show_example) {
      // Load sample sequence into the value property of the field.
      $fld_value = $sequence_example;

      // Add a note to user, default example may be replaced through
      // the admin interface.
      $l = Link::fromTextAndUrl('administrative interface', Url::fromRoute('tripal_blast.configuration'))->toString();
      if ($this->currentUser->hasRole('administrator') || $this->currentUser->hasPermission('administer tripal')) {
        $fld_note = '<div class="tripal-blast-tip">'
          . $this->t('You can set the example sequence through the @note.', ['@note' => $l])
          . '</div>';
      }
    }

    // Update field value and suffix (add a note/tip).
    $form['B']['query'][$fld_name_fasta]['#value'] = $fld_value;
    $form['B']['query'][$fld_name_fasta]['#description'] = $fld_note;

    return $form['B']['query']['FASTA'];
  }

}
