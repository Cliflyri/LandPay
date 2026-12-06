# LandPay Development Instructions

- The authoritative development environment is the NAS.
- Access the project exclusively through SSH at:
  `/media/F-4tb-WD-Red-NAS/Nas Web Root/LandPay`
- Perform all file reading, editing, patching, testing, and Git operations directly on the NAS through SSH.
SSH to the NAS as landpaydev using my existing key C:\Users\Chris\.ssh\landpay_nas_codex, then work in /media/F-4tb-WD-Red-NAS/Nas Web Root/LandPay
- Do not use the Windows F: drive, restore drive mappings, or use local patch helpers.
- If a local patch helper is unavailable, apply changes remotely through SSH.
- Preserve existing uncommitted changes. Never discard or overwrite unrelated work.
- The NAS is the development source, and cPanel is the deployment target.
- Never modify application files directly on cPanel, never push or pull directly.