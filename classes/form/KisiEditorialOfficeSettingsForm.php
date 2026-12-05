<?php

namespace APP\plugins\generic\kisiEditorialOffice\classes\form;

use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistPresetProvider;
use APP\plugins\generic\kisiEditorialOffice\KisiEditorialOfficePlugin;
use APP\template\TemplateManager;
use PKP\form\Form;
use PKP\form\validation\FormValidatorCSRF;
use PKP\form\validation\FormValidatorCustom;
use PKP\form\validation\FormValidatorPost;

class KisiEditorialOfficeSettingsForm extends Form
{
    private KisiEditorialOfficePlugin $plugin;
    private int $contextId;

    public function __construct(KisiEditorialOfficePlugin $plugin, int $contextId)
    {
        $this->plugin = $plugin;
        $this->contextId = $contextId;

        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));

        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
        $this->addCheck(new FormValidatorCustom(
            $this,
            'customChecklistJson',
            FormValidatorCustom::FORM_VALIDATOR_OPTIONAL_VALUE,
            'plugins.generic.kisiEditorialOffice.settings.invalidCustomJson',
            static function ($value): bool {
                $raw = trim((string) $value);
                if ($raw === '') {
                    return true;
                }
                $decoded = json_decode($raw, true);
                return is_array($decoded);
            }
        ));
    }

    public function initData(): void
    {
        $eff = $this->plugin->getEffectiveSettings($this->contextId);

        $this->_data = [
            'enforcementMode' => $eff['enforcementMode'],
            'enableSubmissionStage' => $eff['enableSubmissionStage'],
            'enableReviewStage' => $eff['enableReviewStage'],
            'minCompletedReviewers' => $eff['minCompletedReviewers'],
            'maxSimilarityPercent' => $eff['maxSimilarityPercent'],
            'customChecklistJson' => $eff['customChecklistJson'],
        ];
    }

    public function readInputData(): void
    {
        $this->readUserVars([
            'enforcementMode',
            'enableSubmissionStage',
            'enableReviewStage',
            'minCompletedReviewers',
            'maxSimilarityPercent',
            'customChecklistJson',
            'resetChecklistDefaults',
        ]);
    }

    public function fetch($request, $template = null, $display = false): string
    {
        $templateMgr = TemplateManager::getManager($request);
        $eff = $this->plugin->getEffectiveSettings($this->contextId);
        $defaultItemsJson = json_encode(
            ChecklistPresetProvider::getDefaultItems($eff),
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
        ) ?: '[]';

        $templateMgr->assign([
            'pluginName' => $this->plugin->getName(),
            'enforcementMode' => $this->getData('enforcementMode') ?: $eff['enforcementMode'],
            'enableSubmissionStage' => $this->getData('enableSubmissionStage'),
            'enableReviewStage' => $this->getData('enableReviewStage'),
            'minCompletedReviewers' => (int) ($this->getData('minCompletedReviewers') ?: $eff['minCompletedReviewers']),
            'maxSimilarityPercent' => (int) ($this->getData('maxSimilarityPercent') ?: $eff['maxSimilarityPercent']),
            'customChecklistJson' => (string) $this->getData('customChecklistJson'),
            'defaultChecklistJson' => $defaultItemsJson,
        ]);

        return parent::fetch($request, $template, $display);
    }

    public function execute(...$functionArgs)
    {
        $rawMode = (string) $this->getData('enforcementMode');
        $mode = ($rawMode === KisiEditorialOfficePlugin::MODE_HARD_GATE)
            ? KisiEditorialOfficePlugin::MODE_HARD_GATE
            : KisiEditorialOfficePlugin::MODE_SOFT_GUIDANCE;

        $minRev = max(1, min(10, (int) $this->getData('minCompletedReviewers')));
        $maxSim = max(1, min(100, (int) $this->getData('maxSimilarityPercent')));

        $customJson = trim((string) $this->getData('customChecklistJson'));
        if ($this->getData('resetChecklistDefaults')) {
            $customJson = '';
        }

        $this->plugin->updateSetting($this->contextId, 'enforcementMode', $mode, 'string');
        $this->plugin->updateSetting($this->contextId, 'enableSubmissionStage', (bool) $this->getData('enableSubmissionStage'), 'bool');
        $this->plugin->updateSetting($this->contextId, 'enableReviewStage', (bool) $this->getData('enableReviewStage'), 'bool');
        $this->plugin->updateSetting($this->contextId, 'minCompletedReviewers', $minRev, 'int');
        $this->plugin->updateSetting($this->contextId, 'maxSimilarityPercent', $maxSim, 'int');
        $this->plugin->updateSetting($this->contextId, 'customChecklistJson', $customJson, 'string');

        return parent::execute(...$functionArgs);
    }
}
