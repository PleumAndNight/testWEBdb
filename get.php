<?php
declare(strict_types=1);

// Configuration values
$HighAmbient = 45;  // Temperature threshold for ambient temperature
$UpsHighLoad = 85;  // Percentage threshold for UPS load
$UpsHighTemp = 50;  // Temperature threshold for UPS

// Initialize calculation variables
$SUMdata = 0;
$AVGdata = 0;

// Set timezone
date_default_timezone_set("Asia/Bangkok");

/**
 * Debug logging function
 * @param string $label Log entry label
 * @param string $val Optional value to log
 */
function dbg(string $label, string $val = ""): void {
    $log_filename = 'get_php_log.txt';
    $entry = "[" . date('Y-m-d H:i:s') . "] " . $label;
    if ($val !== "") {
        $entry .= " | " . $val;
    }
    $entry .= "\n";
    file_put_contents($log_filename, $entry, FILE_APPEND);
}

// Check required parameters
if (isset($_GET['submit']) && isset($_GET['id']) && isset($_GET['data'])) {
    dbg("START get.php", "URI=".$_SERVER['REQUEST_URI']." | METHOD=".$_SERVER['REQUEST_METHOD']);
    echo "ACK";
    $date=date('Y-m-d H:i:s');

    $SN = $_GET['id'];
    $data = (explode(",",$_GET['data']));

    $rssi = $data[0];
    $temp = $data[1];
    $humid = $data[2];

    $dataDev = (explode("~",$data[3]));
    $dataUPS = (explode(":",$dataDev[0]));
    $dataLBM = (explode(":",$dataDev[1]));
    $commUPS = 1;
    $commLBM = 1;

    // กำหนดค่าเริ่มต้นสำหรับสถานะ
    $ups_status_value = 'err';
    $ups_status = '000';
    $ups_raw_status = 'err';
    $lbm_temp_status = 'err';
    $lbm_status = '000';

    if (count($dataUPS) == 8) {
        $sqlUPS = "'".$dataUPS[0]."','".$dataUPS[1]."','".$dataUPS[2]."','".$dataUPS[3]."','".$dataUPS[4]."','".$dataUPS[5]."','".$dataUPS[6]."','".$dataUPS[7]."'";
        // ดึงค่า UPS status ดิบมาเก็บไว้เลย
        $ups_raw_status = isset($dataUPS[7]) ? $dataUPS[7] : 'err';
        dbg("UPS Raw Status", "Value from device: " . $ups_raw_status);
        
        // คำนวณค่า ups_status สำหรับ status_id
        if ($dataUPS[0] != "" && $dataUPS[4] != "") {
            $ups_status = "011";  // Normal if has input and output voltage
            if (floatval($dataUPS[3]) > $UpsHighLoad || 
                floatval($dataUPS[6]) > $UpsHighTemp || 
                floatval($dataUPS[0]) < 180) {
                $ups_status = "010";  // Major if there are issues
            }
        } else {
            $ups_status = "000";  // Comm Error if missing critical values
        }
    } else {
        $sqlUPS = "null,null,null,null,null,null,null,'err'";
        $ups_status_value = 'err';
        $ups_raw_status = 'err';
        $ups_status = "000";
        $commUPS = 0;
    }

    dbg("UPS Status Detail", "Raw status (UPS_status): " . $ups_status_value . ", Calculated status (status_id): " . $ups_status);

    if (count($dataLBM) == 10) {
        $sqlLBM = "'".$dataLBM[0]."','".$dataLBM[1]."','".$dataLBM[2]."','".$dataLBM[3]."','".$dataLBM[4]."','".$dataLBM[5]."','".$dataLBM[6]."','".$dataLBM[7]."','".$dataLBM[8]."','".$dataLBM[9]."'";
        $lbm_temp_status = empty($dataLBM[0]) ? 'err' : $dataLBM[0];
        
        // คำนวณ sum และ average สำหรับแบตเตอรี่ 6 ก้อน
        $validBatteryValues = array();
        for ($i = 1; $i <= 6; $i++) {
            if (isset($dataLBM[$i]) && is_numeric($dataLBM[$i])) {
                $value = floatval($dataLBM[$i]);
                if ($value >= 0) {
                    $validBatteryValues[] = $value;
                }
            }
        }
        
        if (count($validBatteryValues) == 6) {
            $SUMdata = array_sum($validBatteryValues);
            $AVGdata = number_format($SUMdata / 6, 2);
        } else {
            $SUMdata = null;
            $AVGdata = null;
        }
    }
    else {
        $sqlLBM = "'err',null,null,null,null,null,null,null,null,null";
        $commLBM = 0;
        $SUMdata = null;
        $AVGdata = null;
    }

    try {
        require "db_config.php";
        
        dbg("Connected to database successfully");

        // ========== หา ups_id จาก ups_devices ==========
        $stmt = $conn->prepare("SELECT ups_id FROM ups_devices WHERE NBserial = ?");
        $stmt->bind_param("s", $SN);
        
        dbg("Query ups_devices by NBserial", "NBserial=" . $SN);
        
        $stmt->execute();
        $result = $stmt->get_result();
        
        $ups_id = "";
        if ($row = $result->fetch_assoc()) {
            $ups_id = $row['ups_id'];
            dbg("Fetched ups_id from ups_devices", $ups_id);
        } else {
            dbg("No matching NBserial in ups_devices", $SN);
        }
        $stmt->close();

        // ========== ตรวจสอบ ups_id ==========
        if($ups_id == ""){
            dbg("Empty ups_id", "NBserial=$SN");
            echo "ACKERR: Unknown NBserial '$SN'. Please add to ups_devices and link ups_id.";
            exit;
        }

        // คำนวณสถานะย่อยของแต่ละระบบ (000/001/010/011)
        $nb_status = ($rssi != "" && $temp != "" && $humid != "") ? "011" : "000";
        
        $ups_status = "000"; // Default to Comm Error
        if ($commUPS) {
            if ($dataUPS[0] != "" && $dataUPS[4] != "") {
                $ups_status = "011"; // Normal if has input and output voltage
                
                // Check for UPS issues
                if (floatval($dataUPS[3]) > $UpsHighLoad) $ups_status = "001"; // High Load
                if (floatval($dataUPS[6]) > $UpsHighTemp) $ups_status = "001"; // High Temperature
                if (floatval($dataUPS[0]) < 180) $ups_status = "010"; // Input Voltage Low
            } else {
                $ups_status = "001"; // Minor if connected but missing data
            }
        }
        
        // กำหนดสถานะ LBM และคำอธิบาย
        $lbm_status = "000";
        $lbm_description = "Cannot communicate with LBM";
        
        if ($commLBM) {
            $lbm_status_bits = isset($dataLBM[0]) ? $dataLBM[0] : "00000000";
            if (strlen($lbm_status_bits) >= 7 && substr($lbm_status_bits, -7, 1) === "1") {
                $lbm_status = "010";
                $lbm_description = "MCU power supply fail";
                dbg("LBM Status", "LBM Status bit6=1");
            } else {
                $batteryVoltages = array();
                
                for ($i = 1; $i <= 6; $i++) {
                    if (isset($dataLBM[$i]) && is_numeric($dataLBM[$i])) {
                        $value = floatval($dataLBM[$i]);
                        if ($value >= 0.2 && $value <= 0.5) {
                            $batteryVoltages[] = $value;
                        }
                    }
                }

                if (count($batteryVoltages) === 6) {
                    $avgVoltage = array_sum($batteryVoltages) / 6;
                    $maxDeviation = 0;
                    
                    foreach ($batteryVoltages as $i => $voltage) {
                        $deviation = abs(($voltage - $avgVoltage) / $avgVoltage) * 100;
                        $maxDeviation = max($maxDeviation, $deviation);
                    }
                    
                    if ($maxDeviation > 10) {
                        $lbm_status = "010";
                        $lbm_description = "Battery fail - High or low voltage from Avg Volt";
                        dbg("LBM Status", $lbm_description);
                    } else {
                        $lbm_status = "011";
                        $lbm_description = "LBM normal";
                        dbg("LBM Status", $lbm_description);
                    }
                } else {
                    $lbm_status = "000";
                    $lbm_description = "Cannot communicate with LBM";
                    dbg("LBM Status", $lbm_description);
                }
            }
        }

        dbg("Status Calculation", "NB:$nb_status UPS:$ups_status LBM:$lbm_status");

        // กำหนดค่าตัวแปรที่จำเป็นทั้งหมด
        if (count($dataUPS) == 8) {
            $input_voltage = $dataUPS[0];
            $input_freq = $dataUPS[1];
            $input_fault_v = $dataUPS[2];
            $output_percent = $dataUPS[3];
            $output_voltage = $dataUPS[4];
            $ups_temperature = $dataUPS[6];
        } else {
            $input_voltage = null;
            $input_freq = null;
            $input_fault_v = null;
            $output_percent = null;
            $output_voltage = null;
            $ups_temperature = null;
        }

        if (count($dataLBM) == 10) {
            $batt_vcell = isset($dataUPS[5]) ? $dataUPS[5] : null;
            $batt1 = $dataLBM[1];
            $batt2 = $dataLBM[2];
            $batt3 = $dataLBM[3];
            $batt4 = $dataLBM[4];
            $batt5 = $dataLBM[5];
            $batt6 = $dataLBM[6];
            $batt_temperature = $dataLBM[7];
            $lbm_temp = $dataLBM[8];
            $current_v = $dataLBM[9];
        } else {
            $batt_vcell = null;
            $batt1 = null;
            $batt2 = null;
            $batt3 = null;
            $batt4 = null;
            $batt5 = null;
            $batt6 = null;
            $batt_temperature = null;
            $lbm_temp = null;
            $current_v = null;
        }

        if ($commLBM) {
            $lbm_temp_status = $dataLBM[0];
        } else {
            $lbm_temp_status = 'err';
        }

        dbg("Values for Database", sprintf(
            "UPS Status: [%s], LBM Status: [%s]",
            $ups_raw_status,
            $lbm_temp_status
        ));

        // ========== UPDATE/INSERT ข้อมูลใน ups_data (เก็บข้อมูลล่าสุดเท่านั้น) ==========
        // ตรวจสอบว่ามี record สำหรับ ups_id นี้แล้วหรือไม่
        $check_stmt = $conn->prepare("SELECT ups_data_id FROM ups_data WHERE ups_id = ?");
        $check_stmt->bind_param("s", $ups_id);
        $check_stmt->execute();
        $check_result = $check_stmt->get_result();
        
        $ups_data_id = null;
        $is_update = false;
        
        if ($row = $check_result->fetch_assoc()) {
            $ups_data_id = $row['ups_data_id'];
            $is_update = true;
            dbg("Found existing ups_data record", "ups_data_id=" . $ups_data_id);
        }
        $check_stmt->close();

        if ($is_update) {
            // UPDATE ข้อมูลที่มีอยู่
            $sql_current = "UPDATE ups_data SET 
                `signal` = ?, `RH` = ?, `last_signal_updated` = ?, 
                `input_voltage` = ?, `input_freq_hz` = ?, `input_fault_v` = ?, 
                `output_i_percent` = ?, `output_voltage` = ?, `batt_v_per_cell` = ?, 
                `ups_temp` = ?, `UPS_status` = ?, `LBM_status` = ?, 
                `batt_1` = ?, `batt_2` = ?, `batt_3` = ?, `batt_4` = ?, `batt_5` = ?, `batt_6` = ?, 
                `batt_temp` = ?, `env_temp` = ?, `LBM_ampTemp` = ?, 
                `avg_voltage` = ?, `sum_batt` = ?, `current_voltage` = ?, 
                `nb_status_id` = ?, `ups_status_id` = ?, `lbm_status_id` = ?
                WHERE `ups_id` = ?";
                
            $stmt_current = $conn->prepare($sql_current);
            $stmt_current->bind_param("ssssssssssssssssssssssssssss",
                $rssi, $humid, $date,
                $input_voltage, $input_freq, $input_fault_v, $output_percent, $output_voltage, $batt_vcell,
                $ups_temperature, $ups_raw_status, $lbm_temp_status,
                $batt1, $batt2, $batt3, $batt4, $batt5, $batt6,
                $batt_temperature, $temp, $lbm_temp,
                $AVGdata, $SUMdata, $current_v,
                $nb_status, $ups_status, $lbm_status,
                $ups_id
            );
            
            if ($stmt_current->execute()) {
                dbg("Data updated in ups_data successfully", "Affected rows: " . $stmt_current->affected_rows);
            } else {
                dbg("Update ups_data Error", $stmt_current->error);
            }
        } else {
            // INSERT ข้อมูลใหม่
            $sql_current = "INSERT INTO ups_data (
                `ups_id`, `signal`, `RH`, `last_signal_updated`, 
                `input_voltage`, `input_freq_hz`, `input_fault_v`, 
                `output_i_percent`, `output_voltage`, `batt_v_per_cell`, 
                `ups_temp`, `UPS_status`, `LBM_status`, 
                `batt_1`, `batt_2`, `batt_3`, `batt_4`, `batt_5`, `batt_6`, 
                `batt_temp`, `env_temp`, `LBM_ampTemp`, 
                `avg_voltage`, `sum_batt`, `current_voltage`, 
                `nb_status_id`, `ups_status_id`, `lbm_status_id`
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            
            $stmt_current = $conn->prepare($sql_current);
            $stmt_current->bind_param("ssssssssssssssssssssssssssss",
                $ups_id, $rssi, $humid, $date,
                $input_voltage, $input_freq, $input_fault_v, $output_percent, $output_voltage, $batt_vcell,
                $ups_temperature, $ups_raw_status, $lbm_temp_status,
                $batt1, $batt2, $batt3, $batt4, $batt5, $batt6,
                $batt_temperature, $temp, $lbm_temp,
                $AVGdata, $SUMdata, $current_v,
                $nb_status, $ups_status, $lbm_status
            );
            
            if ($stmt_current->execute()) {
                $ups_data_id = $conn->insert_id;
                dbg("Data inserted to ups_data successfully", "New ups_data_id=" . $ups_data_id);
            } else {
                dbg("Insert to ups_data Error", $stmt_current->error);
            }
        }
        $stmt_current->close();

        // ========== INSERT ข้อมูลลง ups_data_log (เก็บประวัติทั้งหมด) ==========
        $sql_log = "INSERT INTO ups_data_log (
            `ups_data_id`, `ups_id`, `signal`, `RH`, `last_signal_updated`, 
            `input_voltage`, `input_freq_hz`, `input_fault_v`, 
            `output_i_percent`, `output_voltage`, `batt_v_per_cell`, 
            `ups_temp`, `UPS_status`, `LBM_status`, 
            `batt_1`, `batt_2`, `batt_3`, `batt_4`, `batt_5`, `batt_6`, 
            `batt_temp`, `env_temp`, `LBM_ampTemp`, 
            `avg_voltage`, `sum_batt`, `current_voltage`, 
            `nb_status_id`, `ups_status_id`, `lbm_status_id`
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt_log = $conn->prepare($sql_log);
        $stmt_log->bind_param("issssssssssssssssssssssssssss",
            $ups_data_id, $ups_id, $rssi, $humid, $date,
            $input_voltage, $input_freq, $input_fault_v, $output_percent, $output_voltage, $batt_vcell,
            $ups_temperature, $ups_raw_status, $lbm_temp_status,
            $batt1, $batt2, $batt3, $batt4, $batt5, $batt6,
            $batt_temperature, $temp, $lbm_temp,
            $AVGdata, $SUMdata, $current_v,
            $nb_status, $ups_status, $lbm_status
        );

        if ($stmt_log->execute()) {
            dbg("Data inserted to ups_data_log successfully", "Referenced ups_data_id=" . $ups_data_id);
        } else {
            dbg("Insert to ups_data_log Error", $stmt_log->error);
        }
        $stmt_log->close();

    } catch (Exception $e) {
        dbg("Error", $e->getMessage());
        echo "ACKERR: " . $e->getMessage();
    } finally {
        if (isset($conn)) {
            $conn->close();
        }
    }
}
?>