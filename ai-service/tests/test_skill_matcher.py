"""The free-text skill matcher: tech spellings, exact forms, ordinary-word ambiguity, masking."""

import pytest


def names(taxonomy, text, technical=False):
    return [h.skill.name for h in taxonomy.find(text, technical_context=technical)]


@pytest.mark.parametrize(
    "text, expected",
    [
        ("C, C++, C#", ["C", "C++", "C#"]),
        ("C/C++ and Python", ["C", "C++", "Python"]),
        ("Built services on .NET and ASP.NET Core", [".NET", "ASP.NET"]),
        ("Node.js, JavaScript", ["Node.js", "JavaScript"]),
        ("Wrote the API in node js with express.js", ["Node.js", "Express.js"]),
        ("PL/SQL procedures and SQL views", ["PL/SQL", "SQL"]),
        ("React Native and React", ["React Native", "React"]),
        ("CI/CD with GitHub Actions", ["CI/CD", "GitHub Actions"]),
        ("postgres, k8s, sklearn", ["PostgreSQL", "Kubernetes", "scikit-learn"]),
    ],
)
def test_tech_spellings(taxonomy, text, expected):
    assert names(taxonomy, text, technical=True) == expected


def test_multi_word_forms_allow_any_whitespace(taxonomy):
    assert names(taxonomy, "Machine   Learning and Power\u00a0BI") == ["Machine Learning", "Power BI"]


def test_aliases_are_case_insensitive(taxonomy):
    assert names(taxonomy, "PYTHON, Golang, POSTGRES") == ["Python", "Go", "PostgreSQL"]


def test_exact_forms_need_their_capitalisation(taxonomy):
    # "go" and "react" are ordinary words in lower case.
    assert names(taxonomy, "We go fast and react quickly, using Python") == ["Python"]
    assert names(taxonomy, "Go, Python") == ["Go", "Python"]


@pytest.mark.parametrize(
    "text",
    [
        "Intern, Sample Software (Spring 2023)",
        "Led a Go-to-market launch",
        "Worked in the R&D team",
        "Scored Grade C in the final exam",
        "C-level stakeholders",
        "Spring",  # alone, with no technical context
    ],
)
def test_ordinary_words_are_not_skills(taxonomy, text):
    assert names(taxonomy, text) == []


def test_ambiguous_forms_count_in_technical_context(taxonomy):
    assert names(taxonomy, "Spring", technical=True) == ["Spring"]
    # Another firm skill on the same line also makes it technical.
    assert names(taxonomy, "Built APIs with Spring and Java") == ["Spring", "Java"]
    assert names(taxonomy, "Wrote services in Go and Python") == ["Go", "Python"]


def test_single_letters_need_list_punctuation(taxonomy):
    assert names(taxonomy, "Languages: C, Python", technical=True) == ["C", "Python"]
    assert names(taxonomy, "R", technical=True) == ["R"]
    # "C" in a sentence without list punctuation is not trusted.
    assert names(taxonomy, "Plan C was chosen over Python", technical=True) == ["Python"]
    assert names(taxonomy, "R&D with Python", technical=True) == ["Python"]


def test_single_letters_joined_to_a_skill_by_or_and(taxonomy):
    assert names(taxonomy, "Python or R for analysis would be an advantage") == ["Python", "R"]
    assert names(taxonomy, "Programs in C and C++ for embedded boards") == ["C", "C++"]


@pytest.mark.parametrize(
    "text, expected",
    [
        ("Documented the build with Maven.", ["Maven"]),
        ("Rewrote the batch jobs in Go to cut memory use", ["Go"]),
        ("Built reports using Excel and shared them weekly", ["Microsoft Excel"]),
        ("Joined the team in Spring 2023", []),  # a season, not the framework
        ("Worked with Julia on the launch plan", []),  # a person
        ("Software Engineer, Oracle", []),  # an employer, not the database
    ],
)
def test_ambiguous_tool_names_in_prose(taxonomy, text, expected):
    assert names(taxonomy, text) == expected


def test_bracketed_items_are_tried_with_the_skill_name(taxonomy):
    assert names(taxonomy, "AWS (EC2, S3, IAM, Lambda)", technical=True) == [
        "AWS", "Amazon EC2", "Amazon S3", "AWS IAM", "AWS Lambda",
    ]
    assert names(taxonomy, "Azure (Functions, DevOps)", technical=True) == [
        "Microsoft Azure", "Azure Functions", "Azure DevOps",
    ]
    # Items that are skills on their own stay as they are.
    assert names(taxonomy, "Python (Pandas, NumPy)", technical=True) == ["Python", "Pandas", "NumPy"]


def test_oracle_needs_technical_context(taxonomy):
    assert names(taxonomy, "Database: MySQL, Oracle", technical=True) == ["MySQL", "Oracle Database"]


def test_urls_and_emails_are_masked(taxonomy):
    text = "Portfolio: github.com/demo-user | demo@example.com | https://react.dev/learn | demo.github.io"
    assert names(taxonomy, text, technical=True) == []
    assert names(taxonomy, "Code on GitHub, see github.com/demo") == ["GitHub"]


def test_socket_io_is_not_masked_as_a_domain(taxonomy):
    assert names(taxonomy, "Real-time chat with Socket.IO") == ["WebSockets"]


def test_hit_offsets_point_at_the_original_text(taxonomy):
    text = "Used PostgreSQL daily"
    (hit,) = taxonomy.find(text)
    assert text[hit.start : hit.end] == hit.text == "PostgreSQL"


def test_resolve_and_implied(taxonomy):
    assert taxonomy.resolve("  postgres ").name == "PostgreSQL"
    assert taxonomy.resolve("JS").name == "JavaScript"
    assert taxonomy.resolve("Underwater basket weaving") is None
    assert "sql" in taxonomy.implied_by("PostgreSQL")
    assert "python" in taxonomy.implied_by("Django")
    # Transitive: Next.js -> React -> JavaScript.
    assert {"react", "javascript"} <= taxonomy.implied_by("Next.js")
