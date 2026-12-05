<script>
	$(function() {ldelim}
		$('#kisiEditorialOfficeSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<style>
	.kisi-eo-cfg {
		font-family: "Plus Jakarta Sans", "Inter", system-ui, -apple-system, sans-serif;
		font-size: 13px;
		line-height: 1.5;
		color: #0f172a;
		background: #f8fafc;
		padding: 8px;
		border-radius: 10px;
	}
	.kisi-eo-cfg * { box-sizing: border-box; }
	.kisi-eo-cfg .keo-status-card {
		display: flex;
		align-items: flex-start;
		justify-content: space-between;
		flex-wrap: wrap;
		gap: 10px;
		background: #ffffff;
		border: 1px solid #e2e8f0;
		border-left: 4px solid #0f766e;
		border-radius: 10px;
		padding: 14px 16px;
		margin-bottom: 14px;
		box-shadow: 0 1px 3px rgba(15, 23, 42, 0.05);
	}
	.kisi-eo-cfg .keo-status-pills {
		display: flex;
		flex-wrap: wrap;
		gap: 6px;
		margin-top: 8px;
	}
	.kisi-eo-cfg .keo-pill {
		display: inline-flex;
		align-items: center;
		gap: 4px;
		padding: 2px 9px;
		border-radius: 999px;
		font-size: 11.5px;
		font-weight: 600;
		background: #f1f5f9;
		color: #334155;
		border: 1px solid #e2e8f0;
	}
	.kisi-eo-cfg .keo-pill-teal {
		background: #ccfbf1;
		color: #115e59;
		border-color: #99f6e4;
	}
	.kisi-eo-cfg .keo-pill-amber {
		background: #fef3c7;
		color: #92400e;
		border-color: #fde68a;
	}
	.kisi-eo-cfg details.keo-accordion {
		border: 1px solid #e2e8f0;
		border-radius: 10px;
		margin-bottom: 12px;
		background: #ffffff;
		overflow: hidden;
		box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
	}
	.kisi-eo-cfg details.keo-accordion > summary {
		list-style: none;
		cursor: pointer;
		padding: 12px 16px;
		font-size: 13.5px;
		font-weight: 700;
		color: #0f172a;
		display: flex;
		align-items: center;
		justify-content: space-between;
		gap: 10px;
		user-select: none;
	}
	.kisi-eo-cfg details.keo-accordion > summary::-webkit-details-marker { display: none; }
	.kisi-eo-cfg details.keo-accordion > summary:hover { background: #f8fafc; }
	.kisi-eo-cfg details.keo-accordion[open] > summary { border-bottom: 1px solid #f1f5f9; }
	.kisi-eo-cfg .keo-acc-chevron { font-size: 12px; color: #64748b; transition: transform 0.15s ease; }
	.kisi-eo-cfg details.keo-accordion:not([open]) .keo-acc-chevron { transform: rotate(-90deg); }
	.kisi-eo-cfg .keo-acc-body { padding: 14px 16px; }
	.kisi-eo-cfg .keo-field { margin-bottom: 12px; }
	.kisi-eo-cfg .keo-field:last-child { margin-bottom: 0; }
	.kisi-eo-cfg label.keo-label { display: block; font-weight: 600; margin-bottom: 4px; color: #334155; font-size: 12.5px; }
	.kisi-eo-cfg input[type="number"],
	.kisi-eo-cfg select,
	.kisi-eo-cfg textarea {
		width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #cbd5e1;
		border-radius: 6px; font-size: 13px; background: #ffffff; color: #0f172a;
	}
	.kisi-eo-cfg input[type="number"]:focus,
	.kisi-eo-cfg select:focus,
	.kisi-eo-cfg textarea:focus {
		outline: none; border-color: #0f766e; box-shadow: 0 0 0 3px rgba(15, 118, 110, 0.12);
	}
	.kisi-eo-cfg textarea { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
	.kisi-eo-cfg .keo-hint { font-size: 11.5px; color: #64748b; margin-top: 4px; }
	.kisi-eo-cfg .keo-check { display: flex; align-items: flex-start; gap: 8px; margin-bottom: 8px; font-size: 12.5px; }
	.kisi-eo-cfg .keo-check input[type="checkbox"] { margin-top: 3px; }
	.kisi-eo-cfg .keo-grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
	@media (max-width: 640px) { .kisi-eo-cfg .keo-grid-2 { grid-template-columns: 1fr; } }
	.kisi-eo-cfg .keo-btn-mini {
		display: inline-block; padding: 5px 10px; font-size: 12px; font-weight: 600; border: 1px solid #cbd5e1;
		background: #f8fafc; color: #0f172a; border-radius: 6px; cursor: pointer; margin-top: 6px;
	}
	.kisi-eo-cfg .keo-btn-mini:hover { background: #e2e8f0; }
</style>

<form class="pkp_form kisi-eo-cfg" id="kisiEditorialOfficeSettingsForm" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="kisiEditorialOfficeSettingsNotification"}

	<div class="keo-status-card">
		<div>
			<div style="font-size:13px; color:#334155;">
				{translate key="plugins.generic.kisiEditorialOffice.settings.intro"}
			</div>
			<div class="keo-status-pills">
				<span class="keo-pill {if $enforcementMode === 'hard_gate'}keo-pill-amber{else}keo-pill-teal{/if}">
					Mode: {if $enforcementMode === 'hard_gate'}Hard Gate{else}Soft Guidance{/if}
				</span>
				<span class="keo-pill">
					Tahapan: {if $enableSubmissionStage}Submission{/if}{if $enableSubmissionStage && $enableReviewStage} &amp; {/if}{if $enableReviewStage}Review{/if}{if !$enableSubmissionStage && !$enableReviewStage}Nonaktif{/if}
				</span>
				<span class="keo-pill">Min. Reviewer: {$minCompletedReviewers|escape}</span>
				<span class="keo-pill">Maks. Similaritas: {$maxSimilarityPercent|escape}%</span>
			</div>
		</div>
	</div>

	<details class="keo-accordion" open>
		<summary>
			<span>&#9881;&#65039; {translate key="plugins.generic.kisiEditorialOffice.settings.behaviorSection"}</span>
			<span class="keo-acc-chevron">&#9662;</span>
		</summary>
		<div class="keo-acc-body">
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
	</details>

	<details class="keo-accordion">
		<summary>
			<span>&#128221; {translate key="plugins.generic.kisiEditorialOffice.settings.customSection"}</span>
			<span class="keo-acc-chevron">&#9662;</span>
		</summary>
		<div class="keo-acc-body">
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
	</details>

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
