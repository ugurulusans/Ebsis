<?php
namespace Ebsis\Woo\Admin;

use Ebsis\Woo\Adapters\{WcOrderProvider,WpExchangeRateProvider,WcVendorProvider,WpConfigStorage,WpStoreRepository};
use Ebsis\Core\Services\{TemplateRegistry,CsvExporter,CsvValidator,CrossBorderReportBuilder};

final class Reports
{
    private const TEMPLATES = [
        'hs_export'=>'cross_border_annual',
        'ahs'=>'ahs_monthly_vendors',
        'infrastructure'=>'infrastructure_monthly'
    ];

    public function process(string $key, string $role, array $post): string
    {
        if (!isset(self::TEMPLATES[$role])) throw new \RuntimeException('HS için dönemsel CSV yok.');
        $period = $post['period'];
        if (!preg_match('/^\d{4}-(0[1-9]|1[012])$/D',$period)) throw new \RuntimeException('Dönem geçersiz.');
        $annual = $role === 'hs_export';
        $year = substr($period,0,4);
        $start = new \DateTimeImmutable(($annual ? "$year-01" : $period).'-01',wp_timezone());
        $end = $start->modify($annual ? '+1 year' : '+1 month')->modify('-1 second');
        $template = self::TEMPLATES[$role];
        if ($role === 'ahs' && !empty($post['metrics'])) $template = 'ahs_monthly_metrics';
        $definition = (new TemplateRegistry(storage:new WpConfigStorage()))->get($template,$key);
        $header = $definition->getHeaders();
        if ($post['op']==='validate') {
            $file = $_FILES['csv'] ?? [];
            if (!is_uploaded_file($file['tmp_name'] ?? '') || $file['error'] || $file['size']>5242880
                || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION)) !== 'csv') {
                throw new \RuntimeException('En fazla 5 MB CSV seçin.');
            }
            $csv = file_get_contents($file['tmp_name']);
            if ($csv === false) throw new \RuntimeException('CSV okunamadı.');
            return $this->check($definition,$csv,$period,$annual);
        }
        if ($annual) {
            $store = (new WpStoreRepository())->getStore($key);
            if (!$store) throw new \RuntimeException('Mağaza bulunamadı.');
            $builder = new CrossBorderReportBuilder(new WcOrderProvider(true),new WpExchangeRateProvider());
            $rows = $builder->toTemplateRows($builder->buildForStore($store,(int)$year));
        } else {
            $rows = apply_filters('ebsis_monthly_rows',null,$key,$role,$start,$end,$header,$template);
            if ($rows === null && $template === 'ahs_monthly_vendors') {
                $rows = array_map(static fn($record)=>$record->toTemplateRow(),
                    (new WcVendorProvider())->getVendors($key,$start,$end));
            }
            if (!is_array($rows)) throw new \RuntimeException('Aylık veri bağlayıcısı gerekli.');
        }
        foreach ($rows as $index=>$row) {
            if (array_is_list($row)) {
                if (count($row)!==count($header)) throw new \RuntimeException('Sütun sayısı geçersiz.');
                $rows[$index] = array_combine($header,$row);
            }
        }
        $csv = (new CsvExporter())->export($definition,$rows);
        $this->check($definition,$csv,$period,$annual);
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header("Content-Disposition: attachment; filename=ebsis-$role-$period.csv");
        echo $csv;
        exit;
    }

    private function check(\Ebsis\Core\Schema\TemplateDefinition $definition,string $csv,string $period,bool $annual): string
    {
        $result = (new CsvValidator())->validate($csv,$definition);
        if (!$result['valid']) {
            $error = $result['errors'][0];
            throw new \RuntimeException("CSV satırı {$error['line']} — {$error['message']}");
        }
        foreach (preg_split('/\r\n|\r|\n/',$csv) as $index=>$line) {
            if (!$index || $line==='') continue;
            $row = str_getcsv($line,$result['delimiter'],'"','');
            if ($row[0]!==substr($period,0,4) || (!$annual && (int)$row[1] !== (int)substr($period,5))) {
                throw new \RuntimeException('CSV seçilen dönemle uyuşmuyor.');
            }
        }
        $warnings = array_unique(array_column($result['warnings'],'message'));
        return 'CSV biçimi uygun. Veri satırı sayısı '.$result['row_count'].' '.implode(' ',$warnings);
    }
}
