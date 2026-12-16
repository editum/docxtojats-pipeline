<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:xlink="http://www.w3.org/1999/xlink"
    exclude-result-prefixes="xlink">

    <xsl:template match="ref-list">
        <xsl:variable name="lang-norm" select="lower-case(normalize-space(/article/@xml:lang))"/>
        <section class="references">
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id"/></xsl:attribute>
            </xsl:if>
            <h2>
                <xsl:choose>
                    <xsl:when test="title[normalize-space() != '']">
                        <xsl:apply-templates select="title/node()"/>
                    </xsl:when>
                    <xsl:when test="starts-with($lang-norm, 'es')">Bibliografía</xsl:when>
                    <xsl:when test="starts-with($lang-norm, 'pt')">Bibliografia</xsl:when>
                    <xsl:otherwise>References</xsl:otherwise>
                </xsl:choose>
            </h2>
            <ul>
                <xsl:apply-templates select="ref"/>
            </ul>
        </section>
    </xsl:template>

    <!-- Handle missing surname cleanly when rendering element-citation authors -->
    <xsl:template name="render-authors">
        <xsl:param name="group"/>
        <xsl:for-each select="$group/name">
            <xsl:choose>
                <xsl:when test="normalize-space(surname) != '' and normalize-space(given-names) != ''">
                    <xsl:value-of select="normalize-space(surname)"/>
                    <xsl:text>, </xsl:text>
                    <xsl:value-of select="normalize-space(given-names)"/>
                </xsl:when>
                <xsl:when test="normalize-space(surname) != ''">
                    <xsl:value-of select="normalize-space(surname)"/>
                </xsl:when>
                <xsl:otherwise>
                    <xsl:value-of select="normalize-space(given-names)"/>
                </xsl:otherwise>
            </xsl:choose>
            <xsl:choose>
                <xsl:when test="position() = last()"/>
                <xsl:when test="position() = last() - 1">
                    <xsl:text>, &amp; </xsl:text>
                </xsl:when>
                <xsl:otherwise>
                    <xsl:text>, </xsl:text>
                </xsl:otherwise>
            </xsl:choose>
        </xsl:for-each>
    </xsl:template>

    <!-- Render DOI or fallback ext-link URL -->
    <xsl:template name="render-doi">
        <xsl:choose>
            <xsl:when test="pub-id[@pub-id-type='doi'][normalize-space() != '']">
                <xsl:text> </xsl:text>
                <xsl:variable name="doi" select="normalize-space(pub-id[@pub-id-type='doi'][1])"/>
                <xsl:variable name="doi-url" select="if (starts-with($doi, 'http://') or starts-with($doi, 'https://')) then $doi else concat('https://doi.org/', $doi)"/>
                <a href="{$doi-url}" target="_blank" rel="noopener noreferrer">
                    <xsl:value-of select="$doi-url"/>
                </a>
            </xsl:when>
            <xsl:when test="ext-link[@xlink:href][normalize-space(@xlink:href) != '']">
                <xsl:text> </xsl:text>
                <xsl:variable name="href" select="normalize-space(ext-link[@xlink:href][1]/@xlink:href)"/>
                <a href="{$href}" target="_blank" rel="noopener noreferrer">
                    <xsl:value-of select="$href"/>
                </a>
            </xsl:when>
        </xsl:choose>
    </xsl:template>

</xsl:stylesheet>
