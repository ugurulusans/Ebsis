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

    public static function headerGuide(string $role,bool $export): string
    {
        $templates = [];
        if (isset(self::TEMPLATES[$role])) $templates[] = self::TEMPLATES[$role];
        if ($role==='ahs') $templates[] = 'ahs_monthly_metrics';
        if ($export && $role!=='hs_export') $templates[] = self::TEMPLATES['hs_export'];
        if (!$templates) return 'Standart mağaza için dönemsel CSV gerekmez.';
        $registry = new TemplateRegistry();
        $lines = [];
        foreach ($templates as $template) {
            $lines[] = implode(' → ',$registry->getBuiltIn($template)->getHeaders());
        }
        return implode(' / ',$lines);
    }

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
        $registry = new TemplateRegistry(storage:new WpConfigStorage());
        if ($post['op']==='import') return $this->importHeader($registry,$template,$key);
        $definition = $registry->get($template,$key);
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

    private function importHeader(TemplateRegistry $registry,string $template,string $key): string
    {
        $file = $_FILES['template_csv'] ?? [];
        if (($file['error'] ?? -1)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])
            || $file['size']>65536 || strtolower(pathinfo($file['name'],PATHINFO_EXTENSION))!=='csv') {
            throw new \RuntimeException('En fazla 64 KB boyutunda boş bir CSV şablonu seçin.');
        }
        $csv = file_get_contents($file['tmp_name']);
        if ($csv === false || !preg_match('//u',$csv)) throw new \RuntimeException('UTF-8 CSV kullanın.');
        $csv = rtrim(preg_replace('/^\xEF\xBB\xBF/','',$csv),"\r\n");
        if ($csv === '' || preg_match('/[\x00\r\n]/',$csv)) {
            throw new \RuntimeException('Dosyada yalnızca sütun başlıkları bulunmalıdır.');
        }
        $delimiter = count(str_getcsv($csv,';','"','')) > count(str_getcsv($csv,',','"','')) ? ';' : ',';
        $headers = array_map('trim',str_getcsv($csv,$delimiter,'"',''));
        $base = $registry->getBuiltIn($template);
        if (count($headers)!==count($base->columns) || count(array_unique($headers))!==count($headers)
            || preg_grep('/^(?:$|[=+@-])/',$headers)) {
            throw new \RuntimeException('Başlıkları ve sütun sayısını kontrol edin. Beklenen sıra — '.implode(', ',$base->getHeaders()));
        }
        $columnKeyOverrides = array_combine($headers,array_column($base->columns,'key'));
        // Keep the override profile-specific even when the optional argument order changes.
        $params = (new \ReflectionMethod($registry,'importCustomCsvHeader'))->getParameters();
        $args = [];
        foreach ($params as $param) {
            $name = $param->getName();
            $args[$name] = match (true) {
                $name==='storeKey'=>$key,
                $name==='columnKeyOverrides'=>$columnKeyOverrides,
                str_contains(strtolower($name),'template')=>$template,
                str_contains(strtolower($name),'delimiter')=>$delimiter,
                str_contains(strtolower($name),'map')=>$columnKeyOverrides,
                str_contains(strtolower($name),'keys')=>array_values($columnKeyOverrides),
                str_contains(strtolower($name),'path')=>$file['tmp_name'],
                $param->isDefaultValueAvailable()=>$param->getDefaultValue(),
                default=>$csv
            };
        }
        if (!isset($args['storeKey'])) throw new \RuntimeException('Şablon mağaza bazında kaydedilemiyor.');
        $registry->importCustomCsvHeader(...$args);
        return 'Şablon kaydedildi. '.implode(' · ',array_map(
            static fn($a,$b)=>"$a → $b",$headers,$base->getHeaders()
        ));
    }

    private function check(\Ebsis\Core\Schema\TemplateDefinition $definition,string $csv,string $period,bool $annual): string
    {
        $result = (new CsvValidator())->validate($csv,$definition);
        if (!$result['valid']) {
            $error = $result['errors'][0];
            throw new \RuntimeException("CSV satırı {$error['line']} — {$error['message']}");
        }
        $stream = fopen('php://temp','w+b');
        if ($stream === false) throw new \RuntimeException('CSV okuma alanı açılamadı.');
        try {
            if (fwrite($stream,$csv)!==strlen($csv) || !rewind($stream)) {
                throw new \RuntimeException('CSV okunamadı.');
            }
            $delimiter = $result['delimiter'];
            fgetcsv($stream,0,$delimiter,'"',''); // Validated header
            while (($row = fgetcsv($stream,0,$delimiter,'"','')) !== false) {
                if ($row === [null]) continue;
                if ($row[0]!==substr($period,0,4) || (!$annual && (int)($row[1] ?? 0)!==(int)substr($period,5))) {
                    throw new \RuntimeException('CSV seçilen dönemle uyuşmuyor.');
                }
            }
        } finally {
            fclose($stream);
        }
        $warnings = array_unique(array_column($result['warnings'],'message'));
        return 'CSV biçimi uygun. Veri satırı sayısı '.$result['row_count'].' '.implode(' ',$warnings);
    }
}
