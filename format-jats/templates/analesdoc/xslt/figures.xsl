<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="3.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:xlink="http://www.w3.org/1999/xlink"
    exclude-result-prefixes="xlink">

    <!-- Anales de Documentación: image first, centered inline italic caption underneath -->
    <xsl:template match="fig">
        <figure>
            <xsl:if test="@id">
                <xsl:attribute name="id"><xsl:value-of select="@id"/></xsl:attribute>
            </xsl:if>

            <!-- Image first -->
            <xsl:apply-templates select="graphic | media"/>

            <!-- Caption below image: bold-italic label + italic title (bold-italic "Fuente:") -->
            <xsl:if test="label or caption/title">
                <figcaption class="fig-caption">
                    <xsl:if test="label">
                        <strong class="fig-label"><xsl:value-of select="normalize-space(label)"/></strong>
                        <xsl:if test="caption/title">
                            <xsl:text>. </xsl:text>
                        </xsl:if>
                    </xsl:if>
                    <xsl:if test="caption/title">
                        <xsl:variable name="raw-title" select="normalize-space(caption/title)"/>
                        <xsl:variable name="clean-title" select="replace(replace($raw-title, '^\.\s*', ''), '\s+([.:,;])', '$1')"/>
                        <xsl:analyze-string select="$clean-title" regex="(Fuente:|Source:)">
                            <xsl:matching-substring>
                                <strong><xsl:value-of select="."/></strong>
                            </xsl:matching-substring>
                            <xsl:non-matching-substring>
                                <xsl:value-of select="."/>
                            </xsl:non-matching-substring>
                        </xsl:analyze-string>
                    </xsl:if>
                </figcaption>
            </xsl:if>

            <!-- Optional notes in caption/p -->
            <xsl:if test="caption/p">
                <div class="fig-foot">
                    <xsl:apply-templates select="caption/p"/>
                </div>
            </xsl:if>

            <!-- Optional source attribution -->
            <xsl:if test="attrib">
                <div class="fig-attrib">
                    <xsl:apply-templates select="attrib"/>
                </div>
            </xsl:if>
        </figure>
    </xsl:template>

</xsl:stylesheet>
