<script>
	$(function() {ldelim}
		$('#kisiEditorialOfficeSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<style>
	.kisi-eo-cfg { font-size: 13.5px; line-height: 1.5; color: #1e293b; }
	.kisi-eo-cfg .keo-banner {
		background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 6px; padding: 11px 14px; margin-bottom: 14px;
	}
	.kisi-eo-cfg .keo-card {
		border: 1px solid #e2e8f0; border-radius: 6px; padding: 13px 15px; margin-bottom: 12px; background: #fff;
	}
	.kisi-eo-cfg .keo-card h4 {
		margin: 0 0 10px 0; font-size: 14px; font-weight: 700; color: #0f172a; border-bottom: 1px solid #f1f5f9; padding-bottom: 6px;
	}
	.kisi-eo-cfg .keo-field { margin-bottom: 11px; }
	.kisi-eo-cfg .keo-field:last-child { margin-bottom: 0; }
	.kisi-eo-cfg label.keo-label { display: block; font-weight: 600; margin-bottom: 4px; color: #334155; }
	.kisi-eo-cfg input[type="number"],
	.kisi-eo-cfg select,
	.kisi-eo-cfg textarea {
		width: 100%; box-sizing: border-box; padding: 7px 10px; border: 1px solid #cbd5e1;
		border-radius: 4px; font-size: 13px; background: #fff; color: #0f172a;
	}
	.kisi-eo-cfg textarea { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
	.kisi-eo-cfg .keo-hint { font-size: 12px; color: #64748b; margin-top: 3px; }
	.kisi-eo-cfg .keo-check { display: flex; align-items: flex-start; gap: 8px; margin-bottom: 7px; }
	.kisi-eo-cfg .keo-check input[type="checkbox"] { margin-top: 3px; }
	.kisi-eo-cfg .keo-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
	.kisi-eo-cfg .keo-btn-mini {
		display: inline-block; padding: 4px 9px; font-size: 12px; border: 1px solid #cbd5e1;
		background: #f8fafc; color: #0f172a; border-radius: 4px; cursor: pointer; margin-top: 5px;
	}
	.kisi-eo-cfg .keo-btn-mini:hover { background: #e2e8f0; }
</style>

<form class="pkp_form kisi-eo-cfg" id="kisiEditorialOfficeSettingsForm" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="kisiEditorialOfficeSettingsNotification"}

	<div class="keo-banner">
		{translate key="plugins.generic.kisiEditorialOffice.settings.intro"}
	</div>

	<div class="keo-card">
		<h4>{translate key="plugins.generic.kisiEditorialOffice.settings.behaviorSection"}</h4>
		<div class="keo-field">
			<label class="keo-label" for="keo-mode">{translate key="plugins.generic.kisiEditorialOffice.settings.enforcementMode"}</label>
			<select id="keo-mode" name="enforcementMode">
				<option value="soft_guidance"{if $enforcementMode !== 'hard_gate'} selected{/if}>
					{translate key="plugins.generic.kisiEditorialOffice.settings.enforcementMode.soft"}
				</option>
				<option value="hard_gate"{if $enforcementMode === 'hard_gate'} selected{/if}>
					{translate key="plugins.generic.kisiEditorialOffice.settings.enforcementMode.hard"}
				</option>
			</select>
			<div class="keo-hint">{translate key="plugins.generic.kisiEditorialOffice.settings.enforcementMode.help"}</div>
		</div>

		<div class="keo-field">
			<label class="keo-check">
				<input type="checkbox" name="enableSubmissionStage" value="1"{if $enableSubmissionStage} checked{/if} />
				<span>{translate key="plugins.generic.kisiEditorialOffice.settings.enableSubmissionStage"}</span>
			</label>
			<label class="keo-check">
				<input type="checkbox" name="enableReviewStage" value="1"{if $enableReviewStage} checked{/if} />
				<span>{translate key="plugins.generic.kisiEditorialOffice.settings.enableReviewStage"}</span>
			</label>
		</div>

		<div class="keo-grid-2">
			<div class="keo-field">
				<label class="keo-label" for="keo-min-rev">{translate key="plugins.generic.kisiEditorialOffice.settings.minCompletedReviewers"}</label>
				<input type="number" id="keo-min-rev" name="minCompletedReviewers" min="1" max="10" value="{$minCompletedReviewers|escape}" />
				<div class="keo-hint">{translate key="plugins.generic.kisiEditorialOffice.settings.minCompletedReviewers.help"}</div>
			</div>
			<div class="keo-field">
				<label class="keo-label" for="keo-max-sim">{translate key="plugins.generic.kisiEditorialOffice.settings.maxSimilarityPercent"}</label>
				<input type="number" id="keo-max-sim" name="maxSimilarityPercent" min="1" max="100" value="{$maxSimilarityPercent|escape}" />
				<div class="keo-hint">{translate key="plugins.generic.kisiEditorialOffice.settings.maxSimilarityPercent.help"}</div>
			</div>
		</div>
	</div>

	<div class="keo-card">
		<h4>{translate key="plugins.generic.kisiEditorialOffice.settings.customSection"}</h4>
		<div class="keo-field">
			<label class="keo-label" for="keo-custom-json">{translate key="plugins.generic.kisiEditorialOffice.settings.customChecklistJson"}</label>
			<textarea id="keo-custom-json" name="customChecklistJson" rows="7" placeholder='{$defaultChecklistJson|escape}'>{$customChecklistJson|escape}</textarea>
			<button type="button" class="keo-btn-mini" id="keo-load-preset-btn">{translate key="plugins.generic.kisiEditorialOffice.settings.loadPresetJson"}</button>
			<div class="keo-hint">{translate key="plugins.generic.kisiEditorialOffice.settings.customChecklistJson.help"}</div>
		</div>
		<label class="keo-check" style="margin-top:8px;">
			<input type="checkbox" name="resetChecklistDefaults" value="1" />
			<span>{translate key="plugins.generic.kisiEditorialOffice.settings.resetChecklistDefaults"}</span>
		</label>
	</div>

	{fbvFormButtons submitText="common.save"}
</form>

<script>
	(function() {ldelim}
		var btn = document.getElementById('keo-load-preset-btn');
		var ta = document.getElementById('keo-custom-json');
		if (btn && ta) {ldelim}
			btn.addEventListener('click', function() {ldelim}
				ta.value = {$defaultChecklistJson|json_encode};
			{rdelim});
		{rdelim}
	{rdelim})();
</script>
