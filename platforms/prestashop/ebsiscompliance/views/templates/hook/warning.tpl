<div class="alert alert-warning ebsis-change-warning">
  <strong>{l s='ETBİS 30-day notification' mod='ebsiscompliance'}:</strong>
  {l s='KEP, payment, carrier or domain data changed. Notify ETBİS within 30 days.' mod='ebsiscompliance'}
  <a href="{$ebsis_dashboard_url|escape:'html':'UTF-8'}">{l s='Open dashboard' mod='ebsiscompliance'}</a>
  <ul>
    {foreach from=$ebsis_alerts item=alert}
      <li>
        {$alert.store_key|escape:'html':'UTF-8'}
        — {$alert.field_name|escape:'html':'UTF-8'}
        ({$alert.deadline_at|escape:'html':'UTF-8'})
      </li>
    {/foreach}
  </ul>
</div>
