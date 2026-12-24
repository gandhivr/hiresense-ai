# Demo data

Everything in this folder is **fictional**: the people, their resumes, the companies and the job descriptions. Names like "Rohan Testcase" and "Arjun Placeholder" are deliberately unmistakable.

| Folder | What it is |
|---|---|
| `resumes/*.txt` | The resume texts. Seven are copies of the AI service's sample set (`ai-service/eval/resumes`); `asha-demo.txt` is the demo candidate's own |
| `resumes/*.pdf` | The PDFs the demo uploads, built from the texts by `build_resumes.py` |
| `jobs/*.txt` | Job descriptions for the jobs the demo posts, and the one the demo candidate pastes in from elsewhere |

`php artisan hiresense:demo-data` uses them (see the main README). After editing a `.txt` file, rebuild the PDFs:

```powershell
cd backend\database\demo
..\..\..\ai-service\.venv\Scripts\python build_resumes.py
```
