{*
 * EBSİS ETBİS dashboard for PrestaShop 8.x/9.x legacy admin.
 * Symfony BO themes still render this template through AdminEbsisComplianceController.
*}
<div class="ebsis-dashboard">
  <div class="panel ebsis-checklist">
    <h3>{l s='3 Adımda Hızlı Kurulum' mod='ebsiscompliance'}</h3>
    <p class="help-block">
      {l s='e-Devlet’e CSV yüklemeden önce bu adımları izleyin.' mod='ebsiscompliance'}
    </p>
    <ol class="ebsis-checklist-list">
      {foreach from=$ebsis_dashboard.checklist item=step}
        <li class="ebsis-check-{$step.status|escape:'html':'UTF-8'}">
          <span class="ebsis-check-icon">{$step.icon|escape:'html':'UTF-8'}</span>
          <strong>{$step.title|escape:'html':'UTF-8'}</strong>
          <div>{$step.detail|escape:'html':'UTF-8'}</div>
        </li>
      {/foreach}
    </ol>
  </div>

  <div class="panel">
    <h3><i class="icon-dashboard"></i> {l s='ETBİS dashboard' mod='ebsiscompliance'}</h3>
    <p>
      <strong>{l s='Multistore context' mod='ebsiscompliance'}:</strong>
      {$ebsis_context|escape:'html':'UTF-8'}
    </p>
    <p>
      <strong>{l s='Current role' mod='ebsiscompliance'}:</strong>
      {$ebsis_current_role|escape:'html':'UTF-8'}
    </p>
    <p class="help-block">
      {l s='There is no public ETBİS API. Download the CSV and upload it on e-Devlet.' mod='ebsiscompliance'}
    </p>
    <p class="help-block">
      {l s='The ETBİS QR programme ended in August/September 2025. This screen only scans leftover remnants.' mod='ebsiscompliance'}
    </p>
  </div>

  {if $ebsis_action_message}
    <div class="alert alert-success">{$ebsis_action_message|escape:'html':'UTF-8'}</div>
  {/if}
  {if $ebsis_action_error}
    <div class="alert alert-danger">{$ebsis_action_error|escape:'html':'UTF-8'}</div>
  {/if}

  <div class="panel">
    <h3>{l s='Shop identity prefilled from PrestaShop' mod='ebsiscompliance'}</h3>
    {if $ebsis_dashboard.identities|@count}
      <table class="table">
        <thead>
          <tr>
            <th>{l s='Store' mod='ebsiscompliance'}</th>
            <th>{l s='Shop name' mod='ebsiscompliance'}</th>
            <th>{l s='Domain' mod='ebsiscompliance'}</th>
            <th>{l s='Shop email' mod='ebsiscompliance'}</th>
            <th>{l s='Database country' mod='ebsiscompliance'}</th>
            <th>{l s='Shop details' mod='ebsiscompliance'}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$ebsis_dashboard.identities item=identity}
            <tr>
              <td>{$identity.store_key|escape:'html':'UTF-8'}</td>
              <td>{$identity.shop_name|escape:'html':'UTF-8'}</td>
              <td>{$identity.domain|escape:'html':'UTF-8'}</td>
              <td>{$identity.shop_email|escape:'html':'UTF-8'}</td>
              <td>{$identity.database_country|escape:'html':'UTF-8'}</td>
              <td>{$identity.shop_details|escape:'html':'UTF-8'}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    {/if}
  </div>

  <div class="panel">
    <h3>{l s='VKN groups' mod='ebsiscompliance'}</h3>
    <p class="help-block">
      {l s='Each VKN is exported as its own CSV. Different VKN values are never mixed in one file.' mod='ebsiscompliance'}
    </p>
    {if $ebsis_dashboard.vkn_groups|@count}
      <table class="table">
        <thead>
          <tr>
            <th>{l s='VKN / TCKN' mod='ebsiscompliance'}</th>
            <th>{l s='Stores' mod='ebsiscompliance'}</th>
            <th>{l s='Store count' mod='ebsiscompliance'}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$ebsis_dashboard.vkn_groups item=group}
            <tr>
              <td>
                {if $group.missing_vkn}
                  {l s='VKN missing' mod='ebsiscompliance'}
                {else}
                  {$group.vkn|escape:'html':'UTF-8'}
                {/if}
              </td>
              <td>{$group.store_names|@implode:', '|escape:'html':'UTF-8'}</td>
              <td>{$group.store_count|intval}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    {else}
      <p>{l s='No store is available in the current context.' mod='ebsiscompliance'}</p>
    {/if}
  </div>

  {if $ebsis_dashboard.vendor_warnings|@count}
    <div class="panel">
      <h3>{l s='Vendor data warnings' mod='ebsiscompliance'}</h3>
      <div class="alert alert-warning">
        {l s='Missing vendor amount or order count values are not treated as zero.' mod='ebsiscompliance'}
      </div>
      <table class="table">
        <thead>
          <tr>
            <th>{l s='Store' mod='ebsiscompliance'}</th>
            <th>{l s='Vendor' mod='ebsiscompliance'}</th>
            <th>{l s='Field' mod='ebsiscompliance'}</th>
            <th>{l s='Warning' mod='ebsiscompliance'}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$ebsis_dashboard.vendor_warnings item=warning}
            <tr>
              <td>{$warning.store_key|escape:'html':'UTF-8'}</td>
              <td>{$warning.vendor|escape:'html':'UTF-8'}</td>
              <td>{$warning.field|escape:'html':'UTF-8'}</td>
              <td>{$warning.message|escape:'html':'UTF-8'}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    </div>
  {/if}

  <div class="panel">
    <h3>{l s='30-day change alerts' mod='ebsiscompliance'}</h3>
    {if $ebsis_dashboard.alerts|@count}
      <table class="table">
        <thead>
          <tr>
            <th>{l s='Store' mod='ebsiscompliance'}</th>
            <th>{l s='Field' mod='ebsiscompliance'}</th>
            <th>{l s='Deadline' mod='ebsiscompliance'}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$ebsis_dashboard.alerts item=alert}
            <tr>
              <td>{$alert.store_key|escape:'html':'UTF-8'}</td>
              <td>{$alert.field_name|escape:'html':'UTF-8'}</td>
              <td>{$alert.deadline_at|escape:'html':'UTF-8'}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    {else}
      <p>{l s='No pending 30-day change alerts.' mod='ebsiscompliance'}</p>
    {/if}
    <form method="post" action="{$ebsis_form_action|escape:'html':'UTF-8'}">
      <button class="btn btn-default" type="submit" name="submitEbsisDetectChanges">
        {l s='Run change detection' mod='ebsiscompliance'}
      </button>
    </form>
  </div>

  <div class="panel">
    <h3>{l s='Upload the blank CSV template from e-Devlet' mod='ebsiscompliance'}</h3>
    <p class="help-block">
      {l s='Upload the empty CSV you downloaded from e-Devlet so the export headers match.' mod='ebsiscompliance'}
    </p>
    <form method="post" action="{$ebsis_form_action|escape:'html':'UTF-8'}" enctype="multipart/form-data">
      <div class="form-group">
        <label>{l s='Role' mod='ebsiscompliance'}</label>
        <select name="ebsis_role" class="form-control">
          {foreach from=$ebsis_roles item=role}
            <option value="{$role|escape:'html':'UTF-8'}" {if $role == $ebsis_current_role}selected="selected"{/if}>
              {$role|escape:'html':'UTF-8'}
            </option>
          {/foreach}
        </select>
      </div>
      <div class="form-group">
        <label>{l s='Blank CSV template' mod='ebsiscompliance'}</label>
        <input type="file" name="ebsis_template_file" accept=".csv,text/csv" />
      </div>
      <button class="btn btn-default" type="submit" name="submitEbsisImportTemplate">
        {l s='Import CSV template' mod='ebsiscompliance'}
      </button>
    </form>
  </div>

  <div class="panel">
    <h3>{l s='CSV export' mod='ebsiscompliance'}</h3>
    <form method="post" action="{$ebsis_form_action|escape:'html':'UTF-8'}" class="form-horizontal">
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Role' mod='ebsiscompliance'}</label>
        <div class="col-lg-4">
          <select name="ebsis_role" class="form-control">
            {foreach from=$ebsis_roles item=role}
              <option value="{$role|escape:'html':'UTF-8'}" {if $role == $ebsis_current_role}selected="selected"{/if}>
                {$role|escape:'html':'UTF-8'}
              </option>
            {/foreach}
          </select>
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='VKN group' mod='ebsiscompliance'}</label>
        <div class="col-lg-4">
          <select name="ebsis_vkn_group" class="form-control">
            <option value="">{l s='All VKN groups (separate files)' mod='ebsiscompliance'}</option>
            {foreach from=$ebsis_dashboard.vkn_groups item=group}
              <option value="{$group.group_key|escape:'html':'UTF-8'}">
                {if $group.missing_vkn}{l s='VKN missing' mod='ebsiscompliance'}{else}{$group.vkn|escape:'html':'UTF-8'}{/if}
                ({$group.store_count|intval})
              </option>
            {/foreach}
          </select>
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Store key' mod='ebsiscompliance'}</label>
        <div class="col-lg-4">
          <select name="ebsis_store_key" class="form-control">
            <option value="">{l s='Current context' mod='ebsiscompliance'}</option>
            {foreach from=$ebsis_dashboard.store_keys item=storeKey}
              <option value="{$storeKey|escape:'html':'UTF-8'}">{$storeKey|escape:'html':'UTF-8'}</option>
            {/foreach}
          </select>
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='From' mod='ebsiscompliance'}</label>
        <div class="col-lg-4">
          <input type="date" name="ebsis_from" class="form-control" value="{$smarty.now|date_format:'%Y-%m-01'}" />
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='To' mod='ebsiscompliance'}</label>
        <div class="col-lg-4">
          <input type="date" name="ebsis_to" class="form-control" value="{$smarty.now|date_format:'%Y-%m-%d'}" />
        </div>
      </div>
      <div class="form-group">
        <label class="control-label col-lg-3">{l s='Export year (hs_export)' mod='ebsiscompliance'}</label>
        <div class="col-lg-4">
          <input type="number" name="ebsis_year" class="form-control" value="" />
        </div>
      </div>
      <div class="form-group">
        <div class="col-lg-offset-3 col-lg-4">
          <label>
            <input type="checkbox" name="ebsis_consolidated" value="1" />
            {l s='Consolidate stores that share the same VKN' mod='ebsiscompliance'}
          </label>
        </div>
      </div>
      <div class="form-group">
        <div class="col-lg-offset-3 col-lg-4">
          <button class="btn btn-primary" type="submit" name="submitEbsisExport">
            {l s='Export CSV' mod='ebsiscompliance'}
          </button>
        </div>
      </div>
      <p class="help-block">
        {l s='Decimals use a dot. An empty month produces a header-only CSV.' mod='ebsiscompliance'}
      </p>
      <p class="help-block">
        {l s='If more than one VKN is selected, a ZIP with one CSV per VKN is downloaded.' mod='ebsiscompliance'}
      </p>
    </form>
    {if $ebsis_csv_preview}
      <pre class="ebsis-csv-preview">{$ebsis_csv_preview|escape:'html':'UTF-8'}</pre>
    {/if}
  </div>

  <div class="panel">
    <h3>{l s='CSV validate' mod='ebsiscompliance'}</h3>
    <form method="post" action="{$ebsis_form_action|escape:'html':'UTF-8'}" enctype="multipart/form-data">
      <div class="form-group">
        <label>{l s='Role' mod='ebsiscompliance'}</label>
        <select name="ebsis_role" class="form-control">
          {foreach from=$ebsis_roles item=role}
            <option value="{$role|escape:'html':'UTF-8'}">{$role|escape:'html':'UTF-8'}</option>
          {/foreach}
        </select>
      </div>
      <div class="form-group">
        <label>{l s='CSV file' mod='ebsiscompliance'}</label>
        <input type="file" name="ebsis_csv_file" accept=".csv,text/csv" />
      </div>
      <div class="form-group">
        <label>{l s='Or paste CSV' mod='ebsiscompliance'}</label>
        <textarea name="ebsis_csv_content" class="form-control" rows="6"></textarea>
      </div>
      <button class="btn btn-default" type="submit" name="submitEbsisValidate">
        {l s='Validate CSV' mod='ebsiscompliance'}
      </button>
    </form>
    {if $ebsis_validation}
      <div class="alert {if $ebsis_validation.valid}alert-success{else}alert-danger{/if}">
        {if $ebsis_validation.valid}
          {l s='CSV is valid.' mod='ebsiscompliance'}
        {else}
          {l s='CSV is invalid.' mod='ebsiscompliance'}
        {/if}
      </div>
      {if $ebsis_validation.errors|@count}
        <ul>
          {foreach from=$ebsis_validation.errors item=error}
            <li>{$error|escape:'html':'UTF-8'}</li>
          {/foreach}
        </ul>
      {/if}
      {if $ebsis_validation.warnings|@count}
        <ul>
          {foreach from=$ebsis_validation.warnings item=warning}
            <li>{$warning|escape:'html':'UTF-8'}</li>
          {/foreach}
        </ul>
      {/if}
    {/if}
  </div>

  <div class="panel">
    <h3>{l s='Legacy QR scan' mod='ebsiscompliance'}</h3>
    <form method="post" action="{$ebsis_form_action|escape:'html':'UTF-8'}">
      <button class="btn btn-warning" type="submit" name="submitEbsisQrScan">
        {l s='Scan leftover ETBİS QR remnants' mod='ebsiscompliance'}
      </button>
    </form>
    {if $ebsis_qr_findings|@count}
      <table class="table">
        <thead>
          <tr>
            <th>{l s='Location' mod='ebsiscompliance'}</th>
            <th>{l s='Snippet' mod='ebsiscompliance'}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$ebsis_qr_findings item=finding}
            <tr>
              <td>{if isset($finding.source)}{$finding.source|escape:'html':'UTF-8'}{elseif isset($finding.location)}{$finding.location|escape:'html':'UTF-8'}{/if}</td>
              <td>{if isset($finding.matched_snippet)}{$finding.matched_snippet|escape:'html':'UTF-8'}{elseif isset($finding.snippet)}{$finding.snippet|escape:'html':'UTF-8'}{/if}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
    {/if}
  </div>

  <div class="panel">
    <h3>{l s='Update check' mod='ebsiscompliance'}</h3>
    <form method="post" action="{$ebsis_form_action|escape:'html':'UTF-8'}">
      <select name="ebsis_channel" class="form-control ebsis-channel">
        <option value="stable">stable</option>
        <option value="beta">beta</option>
      </select>
      <button class="btn btn-default" type="submit" name="submitEbsisUpdateCheck">
        {l s='Check for updates' mod='ebsiscompliance'}
      </button>
    </form>
    {if $ebsis_update_status}
      <pre>{$ebsis_update_status|@json_encode|escape:'html':'UTF-8'}</pre>
    {/if}
  </div>
</div>
