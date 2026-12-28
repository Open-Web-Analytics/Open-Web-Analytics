<?php

/**
 * Base's CLI commands, the name typed after cmd= => the action it runs.
 *
 * Base\Module::registerCliCommands() registers each entry with
 * registerCliCommand(). The action must be in config/actions.php.
 */
return [
    'core-update-schema'          => 'base.coreUpdateSchemaCli',
    // Runs without OWA booted (Controller\Cli::needsBoot()).
    'version-info'                => 'base.versionInfoCli',
    'strings-extract'             => 'base.stringsExtractCli',
    'v1-drop'                     => 'base.v1DropCli',
    'backup'                      => 'base.backupCli',
    'tables-cleanup'              => 'base.tablesCleanupCli',
    'core-update'                 => 'base.coreUpdateCli',
    'core-update-status'          => 'base.coreUpdateStatusCli',
    'core-install'                => 'base.coreInstallCli',
    'drain-tracker-ingest'        => 'base.drainTrackerIngestCli',
    'tracker-ingest-replay'       => 'base.trackerIngestReplayCli',
    'tracker-ingest-provision'    => 'base.trackerIngestProvisionCli',
    'activate'                    => 'base.moduleActivateCli',
    'deactivate'                  => 'base.moduleDeactivateCli',
    'add-site'                    => 'base.sitesAddCli',
    'property'                    => 'base.propertyCli',
    'prune-event-queue-archives'  => 'base.pruneEventQueueArchivesCli',
    'storage-events-status'       => 'base.partitionStatusCli',
    'storage-events-prune'        => 'base.partitionDropCli',
    'storage-events-reorganize'   => 'base.partitionReorganizeCli',
    'storage-events-rotate'       => 'base.partitionRotateCli',
    'change-password'             => 'base.changeUserPasswordCli',
    'app-password-create'         => 'base.appPasswordCreateCli',
    'app-password-list'           => 'base.appPasswordListCli',
    'app-password-revoke'         => 'base.appPasswordRevokeCli',
    'reset-secrets'               => 'base.resetSecretsCli',
    'schedule-run'                => 'base.scheduleRunCli',
    'schedule-status'             => 'base.scheduleStatusCli',
    'instance-info'               => 'base.instanceInfoCli',
    'server-check'                => 'base.serverCheckCli',
    'aws-check'                   => 'base.awsCheckCli',
    'storage-reporting-build'     => 'base.cubeRebuildCli',
    'storage-reporting-load'      => 'base.cubeLoadCli',
    'storage-reporting-optimize'  => 'base.storageReportingOptimizeCli',
    'storage-reporting-prune'     => 'base.storageReportingPruneCli',
    'storage-reporting-update-schema' => 'base.storageReportingUpdateSchemaCli',
    'jobs'                        => 'base.jobsCli',
    'jobs-retry'                  => 'base.jobsRetryCli',
    'jobs-forget'                 => 'base.jobsForgetCli',
    'jobs-prune'                  => 'base.jobsPruneCli',
    'publish-trackers'            => 'base.trackerPublishCli',
    'settings'                    => 'base.settingsCli',
    'settings-set'                => 'base.settingsSetCli',
    'settings-unset'              => 'base.settingsUnsetCli',
    'custom-dimension-list'       => 'base.customDimensionListCli',
    'custom-dimension-apply'      => 'base.customDimensionApplyCli',
    'custom-dimension-register'   => 'base.customDimensionRegisterCli',
    'custom-dimension-deregister' => 'base.customDimensionDeregisterCli',
];
