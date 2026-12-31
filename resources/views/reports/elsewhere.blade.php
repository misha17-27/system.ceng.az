{{-- No machine stands in the building of the report, but in others: whoever sees one of them here reads where its time belongs. --}}
Bu binada texnika yazılmayıb. Başqa binada var: {{ implode('; ', $elsewhere) }}. Vaxtı həmin binanın hesabatında yazılır. Bu binaya keçibsə, {{ auth()->user()->editsTerms() ? 'texnikanın səhifəsində binasını dəyişin' : 'binasını layihə rəhbəri dəyişir' }}.
