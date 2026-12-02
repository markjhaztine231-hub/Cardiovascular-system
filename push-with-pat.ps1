Set-Location -LiteralPath $PSScriptRoot

$owner = 'markjhaztine231-hub'
$repo = 'Cardiovascular-system'
$branch = 'deploy/elastic-beanstalk'
$cleanRemote = "https://github.com/${owner}/${repo}.git"

$secureToken = Read-Host -Prompt 'GitHub personal access token (repo scope)' -AsSecureString
$ptr = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($secureToken)

try {
    $token = [System.Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
} finally {
    [System.Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
}

if ([string]::IsNullOrWhiteSpace($token)) {
    throw 'No token entered.'
}

$tokenRemote = "https://${owner}:${token}@github.com/${owner}/${repo}.git"
$env:GIT_TERMINAL_PROMPT = '0'

git remote set-url origin $tokenRemote

try {
    git push --quiet origin $branch

    if ($LASTEXITCODE -eq 0) {
        Write-Host 'Push successful.'
    } else {
        Write-Error "Push failed with exit code $LASTEXITCODE."
    }
} finally {
    git remote set-url origin $cleanRemote
    $token = $null
}
