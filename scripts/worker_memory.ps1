# worker_memory.ps1
# Returns exact OS memory for each running `queue:work` worker process as JSON.
#   working_set  = total working set (Task Manager > Details > "Working set (memory)")
#   private_ws   = private working set (Task Manager default "Memory" column)
# Numbers are in bytes.

$procs = Get-CimInstance Win32_Process -Filter "Name='php.exe'" |
    Where-Object { $_.CommandLine -like '*queue:work*' }

# Per-PID private working set comes from the perf counter class.
$perf = @{}
Get-CimInstance Win32_PerfFormattedData_PerfProc_Process |
    Where-Object { $_.IDProcess -ne 0 } |
    ForEach-Object { $perf[[int]$_.IDProcess] = [int64]$_.WorkingSetPrivate }

$result = foreach ($p in $procs) {
    [PSCustomObject]@{
        pid         = [int]$p.ProcessId
        working_set = [int64]$p.WorkingSetSize
        private_ws  = if ($perf.ContainsKey([int]$p.ProcessId)) { $perf[[int]$p.ProcessId] } else { $null }
    }
}

# @(...) forces array form even when there is a single worker.
ConvertTo-Json -InputObject @($result) -Compress
