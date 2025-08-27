<?php
declare(strict_types=1);

set_time_limit(0);
ini_set('memory_limit', '512M');

require "db_config.php";

// Configuration
$BATCH_SIZE = 1000; 
$TOTAL_RECORDS = 10000000; 
$START_DATE = '2023-01-01 00:00:00';
$END_DATE = '2025-08-27 23:59:59';

// Get all UPS devices
$ups_devices = [];
$result = $conn->query("SELECT ups_id FROM ups_devices");
while ($row = $result->fetch_assoc()) {
    $ups_devices[] = $row['ups_id'];
}
if (empty($ups_devices)) die("No UPS devices found in ups_devices table!\n");

echo "Found " . count($ups_devices) . " UPS devices\n";
echo "Generating $TOTAL_RECORDS records in batches of $BATCH_SIZE\n";
echo "Date range: $START_DATE to $END_DATE\n\n";

// Status combinations (weighted)
$status_combinations = [
    ['nb'=>'011','ups'=>'011','lbm'=>'011','weight'=>70],
    ['nb'=>'000','ups'=>'011','lbm'=>'011','weight'=>10],
    ['nb'=>'011','ups'=>'000','lbm'=>'011','weight'=>5],
    ['nb'=>'011','ups'=>'011','lbm'=>'000','weight'=>5],
    ['nb'=>'011','ups'=>'010','lbm'=>'011','weight'=>3],
    ['nb'=>'011','ups'=>'001','lbm'=>'011','weight'=>2],
    ['nb'=>'010','ups'=>'011','lbm'=>'011','weight'=>2],
    ['nb'=>'011','ups'=>'011','lbm'=>'010','weight'=>2],
    ['nb'=>'000','ups'=>'000','lbm'=>'000','weight'=>1],
];

// Build weighted array
$weighted_status = [];
foreach ($status_combinations as $combo) {
    for ($i = 0; $i < $combo['weight']; $i++) $weighted_status[] = $combo;
}

// --- Helper functions ---

function generateUPSStatus($status_id) {
    return match($status_id) {
        '000' => 'err',
        '001' => '10000000',
        '010' => '01000000',
        '011' => '00000000',
        default => 'err'
    };
}

function generateLBMStatus($status_id) {
    return match($status_id) {
        '000' => 'err',
        '010' => '01000000',
        '011' => '00000000',
        default => 'err'
    };
}

function generateRandomTimestamp($start_date, $end_date) {
    $start_ts = strtotime($start_date);
    $end_ts = strtotime($end_date);
    return date('Y-m-d H:i:s', rand($start_ts, $end_ts));
}

function generateRealisticData($ups_id, $timestamp, $status_combo) {
    $data = [
        'ups_data_id'=>null,
        'ups_id'=>$ups_id,
        'signal'=>rand(-100,-50),
        'RH'=>rand(30,90)+rand(0,99)/100,
        'last_signal_updated'=>$timestamp,
        'nb_status_id'=>$status_combo['nb'],
        'ups_status_id'=>$status_combo['ups'],
        'lbm_status_id'=>$status_combo['lbm'],
    ];

    // UPS data
    if($status_combo['ups']==='000'){
        $data += [
            'input_voltage'=>null,'input_freq_hz'=>null,'input_fault_v'=>null,
            'output_i_percent'=>null,'output_voltage'=>null,'batt_v_per_cell'=>null,
            'ups_temp'=>null,'UPS_status'=>'err'
        ];
    } else {
        $base_input_v = $status_combo['ups']==='010' ? rand(160,190) : rand(210,240);
        $base_load = $status_combo['ups']==='010' ? rand(80,95) : rand(10,70);
        $base_temp = $status_combo['ups']==='010' ? rand(45,60) : rand(25,40);

        $data += [
            'input_voltage'=>$base_input_v+(rand(-50,50)/10),
            'input_freq_hz'=>50+(rand(-20,20)/100),
            'input_fault_v'=>rand(180,240)+(rand(0,99)/100),
            'output_i_percent'=>$base_load+(rand(-100,100)/100),
            'output_voltage'=>rand(210,230)+(rand(0,99)/100),
            'batt_v_per_cell'=>rand(190,240)/10,
            'ups_temp'=>$base_temp+(rand(-50,50)/10),
            'UPS_status'=>generateUPSStatus($status_combo['ups'])
        ];
    }

    // LBM data
    if($status_combo['lbm']==='000'){
        $data += [
            'LBM_status'=>'err',
            'batt_1'=>null,'batt_2'=>null,'batt_3'=>null,'batt_4'=>null,'batt_5'=>null,'batt_6'=>null,
            'batt_temp'=>null,'LBM_ampTemp'=>null,'avg_voltage'=>null,'sum_batt'=>null,'current_voltage'=>null
        ];
    } else {
        $base_voltage = $status_combo['lbm']==='010' ? rand(15,25)/100 : rand(35,45)/100;
        $batteries=[];
        for($i=1;$i<=6;$i++) $batteries[$i]=$base_voltage+(rand(-50,50)/1000);
        $avg_voltage=array_sum($batteries)/6;
        $sum_voltage=array_sum($batteries);
        $data += [
            'LBM_status'=>generateLBMStatus($status_combo['lbm']),
            'batt_1'=>$batteries[1],'batt_2'=>$batteries[2],'batt_3'=>$batteries[3],
            'batt_4'=>$batteries[4],'batt_5'=>$batteries[5],'batt_6'=>$batteries[6],
            'batt_temp'=>rand(20,50)+(rand(0,99)/100),
            'LBM_ampTemp'=>rand(20,45)+(rand(0,99)/100),
            'avg_voltage'=>round($avg_voltage,2),
            'sum_batt'=>round($sum_voltage,2),
            'current_voltage'=>rand(20,30)+(rand(0,99)/100)
        ];
    }

    // Environment temperature
    $data['env_temp'] = ($status_combo['nb']==='010'?rand(45,55):rand(20,35))+(rand(-20,20)/10);

    // Overall status
    $statuses = [$data['nb_status_id'],$data['ups_status_id'],$data['lbm_status_id']];
    $data['status_id']='011';
    if(in_array('000',$statuses)) $data['status_id']='000';
    elseif(in_array('010',$statuses)) $data['status_id']='010';
    elseif(in_array('001',$statuses)) $data['status_id']='001';

    return $data;
}

// --- Prepare statements ---
$stmt_check = $conn->prepare("SELECT ups_data_id FROM ups_data WHERE ups_id=?");
$stmt_update = $conn->prepare("UPDATE ups_data SET 
    `signal`=?, RH=?, last_signal_updated=?, input_voltage=?, input_freq_hz=?, input_fault_v=?,
    output_i_percent=?, output_voltage=?, batt_v_per_cell=?, ups_temp=?, UPS_status=?, LBM_status=?,
    batt_1=?, batt_2=?, batt_3=?, batt_4=?, batt_5=?, batt_6=?,
    batt_temp=?, env_temp=?, LBM_ampTemp=?, avg_voltage=?, sum_batt=?, current_voltage=?,
    nb_status_id=?, ups_status_id=?, lbm_status_id=? WHERE ups_id=?");
$stmt_insert = $conn->prepare("INSERT INTO ups_data (
    ups_id, `signal`, RH, last_signal_updated, input_voltage, input_freq_hz, input_fault_v,
    output_i_percent, output_voltage, batt_v_per_cell, ups_temp, UPS_status, LBM_status,
    batt_1, batt_2, batt_3, batt_4, batt_5, batt_6, batt_temp, env_temp, LBM_ampTemp,
    avg_voltage, sum_batt, current_voltage, nb_status_id, ups_status_id, lbm_status_id
) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
$stmt_log = $conn->prepare("INSERT INTO ups_data_log (
    ups_data_id, ups_id, `signal`, RH, last_signal_updated, input_voltage, input_freq_hz, input_fault_v,
    output_i_percent, output_voltage, batt_v_per_cell, ups_temp, UPS_status, LBM_status,
    batt_1, batt_2, batt_3, batt_4, batt_5, batt_6, batt_temp, env_temp, LBM_ampTemp,
    avg_voltage, sum_batt, current_voltage, nb_status_id, ups_status_id, lbm_status_id
) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

// --- Generate & insert data ---
$total_inserted=0;
$start_time=time();
for($batch=0;$batch<($TOTAL_RECORDS/$BATCH_SIZE);$batch++){
    $batch_data=[];
    for($i=0;$i<$BATCH_SIZE;$i++){
        $ups_id=$ups_devices[array_rand($ups_devices)];
        $timestamp=generateRandomTimestamp($START_DATE,$END_DATE);
        $status_combo=$weighted_status[array_rand($weighted_status)];
        $batch_data[]=generateRealisticData($ups_id,$timestamp,$status_combo);
    }

    foreach($batch_data as $record){
        $ups_id = $record['ups_id'];
        $stmt_check->bind_param("s",$ups_id);
        $stmt_check->execute();
        $res=$stmt_check->get_result();
        $row=$res->fetch_assoc();
        if($row){
            $stmt_update->bind_param(
                "ssssssssssssssssssssssssssss",
                $record['signal'],$record['RH'],$record['last_signal_updated'],
                $record['input_voltage'],$record['input_freq_hz'],$record['input_fault_v'],
                $record['output_i_percent'],$record['output_voltage'],$record['batt_v_per_cell'],
                $record['ups_temp'],$record['UPS_status'],$record['LBM_status'],
                $record['batt_1'],$record['batt_2'],$record['batt_3'],$record['batt_4'],$record['batt_5'],$record['batt_6'],
                $record['batt_temp'],$record['env_temp'],$record['LBM_ampTemp'],
                $record['avg_voltage'],$record['sum_batt'],$record['current_voltage'],
                $record['nb_status_id'],$record['ups_status_id'],$record['lbm_status_id'],
                $ups_id
            );
            $stmt_update->execute();
            $ups_data_id = $row['ups_data_id'];
        } else {
            $stmt_insert->bind_param(
                "ssssssssssssssssssssssssssss",
                $record['ups_id'],$record['signal'],$record['RH'],$record['last_signal_updated'],
                $record['input_voltage'],$record['input_freq_hz'],$record['input_fault_v'],
                $record['output_i_percent'],$record['output_voltage'],$record['batt_v_per_cell'],
                $record['ups_temp'],$record['UPS_status'],$record['LBM_status'],
                $record['batt_1'],$record['batt_2'],$record['batt_3'],$record['batt_4'],$record['batt_5'],$record['batt_6'],
                $record['batt_temp'],$record['env_temp'],$record['LBM_ampTemp'],
                $record['avg_voltage'],$record['sum_batt'],$record['current_voltage'],
                $record['nb_status_id'],$record['ups_status_id'],$record['lbm_status_id']
            );
            $stmt_insert->execute();
            $ups_data_id = $conn->insert_id;
        }

        $stmt_log->bind_param(
            "issssssssssssssssssssssssssss",
            $ups_data_id,$record['ups_id'],$record['signal'],$record['RH'],$record['last_signal_updated'],
            $record['input_voltage'],$record['input_freq_hz'],$record['input_fault_v'],
            $record['output_i_percent'],$record['output_voltage'],$record['batt_v_per_cell'],
            $record['ups_temp'],$record['UPS_status'],$record['LBM_status'],
            $record['batt_1'],$record['batt_2'],$record['batt_3'],$record['batt_4'],$record['batt_5'],$record['batt_6'],
            $record['batt_temp'],$record['env_temp'],$record['LBM_ampTemp'],
            $record['avg_voltage'],$record['sum_batt'],$record['current_voltage'],
            $record['nb_status_id'],$record['ups_status_id'],$record['lbm_status_id']
        );
        $stmt_log->execute();
    }

    $total_inserted+=$BATCH_SIZE;
    $elapsed=time()-$start_time;
    $rate=$total_inserted/$elapsed;
    $remaining=($TOTAL_RECORDS-$total_inserted)/$rate;
    printf("Batch %d inserted. Total %d/%d. ETA: %ds\n",$batch+1,$total_inserted,$TOTAL_RECORDS,round($remaining));
}

echo "All done! Total inserted: $total_inserted\n";

$stmt_check->close();
$stmt_update->close();
$stmt_insert->close();
$stmt_log->close();
$conn->close();
?>
